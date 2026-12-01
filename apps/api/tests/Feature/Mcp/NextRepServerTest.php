<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\NextRepServer;
use App\Mcp\Tools\AppendFieldNote;
use App\Mcp\Tools\CreateTrainingTemplate;
use App\Mcp\Tools\DeleteTrainingTemplate;
use App\Mcp\Tools\GetCurrentTrainingProgramme;
use App\Mcp\Tools\SubmitWorkoutSession;
use App\Mcp\Tools\UpdateTrainingTemplate;
use App\Models\Exercise;
use App\Models\User;
use App\Models\WorkoutTemplate;
use App\Models\WorkoutTemplateEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NextRepServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_http_server_requires_authentication(): void
    {
        $this->postJson('/mcp/nextrep', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [],
        ])->assertUnauthorized();
    }

    public function test_integration_routes_return_json_for_unauthenticated_requests(): void
    {
        $this->get('/api/integrations/chatgpt/programme')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->post('/mcp/nextrep')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_the_http_server_advertises_the_available_tools(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

        $this->postJson('/mcp/nextrep', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [],
        ], [
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk()
            ->assertJsonPath('result.tools.0.name', 'get_current_training_programme')
            ->assertJsonPath('result.tools.1.name', 'create_training_template')
            ->assertJsonPath('result.tools.2.name', 'update_training_template')
            ->assertJsonPath('result.tools.3.name', 'delete_training_template')
            ->assertJsonPath('result.tools.4.name', 'submit_workout_session')
            ->assertJsonPath('result.tools.5.name', 'get_field_notes')
            ->assertJsonPath('result.tools.6.name', 'append_field_note')
            ->assertJsonPath('result.tools.4.annotations.idempotentHint', true)
            ->assertJsonPath('result.tools.6.annotations.openWorldHint', false)
            ->assertJsonStructure([
                'result' => [
                    'tools' => [
                        '*' => ['inputSchema', 'outputSchema', 'annotations'],
                    ],
                ],
            ]);
    }

    public function test_it_returns_the_authenticated_users_training_programme(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $exercise = Exercise::factory()->create(['exercise_name' => 'Back Squat']);
        $template = WorkoutTemplate::factory()->for($user)->create([
            'title' => 'Strength A',
            'description' => 'Primary strength session',
        ]);

        WorkoutTemplateEntry::factory()->for($template, 'template')->for($exercise)->create([
            'sets' => 5,
            'reps' => 3,
            'weight' => 120,
            'notes' => 'Leave one rep in reserve',
        ]);
        WorkoutTemplate::factory()->for($otherUser)->create();

        $this->withScopes($user, ['mcp:read']);

        NextRepServer::actingAs($user)
            ->tool(GetCurrentTrainingProgramme::class)
            ->assertStructuredContent([
                'status' => 'ok',
                'programmes' => [[
                    'programme_id' => $template->id,
                    'title' => 'Strength A',
                    'description' => 'Primary strength session',
                    'exercises' => [[
                        'entry_id' => $template->entries()->sole()->id,
                        'exercise_id' => $exercise->id,
                        'exercise_name' => 'Back Squat',
                        'sets' => 5,
                        'repetitions' => 3,
                        'weight' => 120.0,
                        'notes' => 'Leave one rep in reserve',
                    ]],
                ]],
            ]);
    }

    public function test_template_tools_create_update_and_delete_an_athletes_template(): void
    {
        $user = User::factory()->create();
        $press = Exercise::factory()->create();
        $row = Exercise::factory()->create();
        $this->withScopes($user, ['mcp:write']);

        NextRepServer::actingAs($user)
            ->tool(CreateTrainingTemplate::class, [
                'confirmed' => true,
                'title' => 'Upper A',
                'entries' => [[
                    'exercise_id' => $press->id,
                    'sets' => 3,
                    'repetitions' => 8,
                    'weight' => 30,
                ]],
            ])->assertStructuredContent([
                'template_id' => 1,
                'save_status' => 'created',
            ]);

        NextRepServer::actingAs($user)
            ->tool(UpdateTrainingTemplate::class, [
                'template_id' => 1,
                'confirmed' => true,
                'entries' => [[
                    'exercise_id' => $row->id,
                    'sets' => 4,
                    'repetitions' => 10,
                    'weight' => 45,
                ]],
            ])->assertStructuredContent([
                'template_id' => 1,
                'save_status' => 'updated',
            ]);

        $this->assertDatabaseHas('workout_template_entries', [
            'workout_template_id' => 1,
            'exercise_id' => $row->id,
            'sets' => 4,
            'reps' => 10,
        ]);

        NextRepServer::actingAs($user)
            ->tool(DeleteTrainingTemplate::class, [
                'template_id' => 1,
                'confirmed' => true,
            ])->assertStructuredContent([
                'template_id' => 1,
                'save_status' => 'deleted',
            ]);
        NextRepServer::actingAs($user)
            ->tool(DeleteTrainingTemplate::class, [
                'template_id' => 1,
                'confirmed' => true,
            ])->assertStructuredContent([
                'template_id' => 1,
                'save_status' => 'already_deleted',
            ]);
    }

    public function test_workout_submission_is_idempotent(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        $this->withScopes($user, ['mcp:write']);

        $arguments = [
            'idempotency_key' => 'gym-ralph-2026-11-30-strength-a',
            'title' => 'Strength A complete',
            'date' => '2026-11-30',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => 3,
                'reps' => 5,
                'weight' => 100,
                'notes' => 'Solid final set',
            ]],
        ];

        NextRepServer::actingAs($user)
            ->tool(SubmitWorkoutSession::class, $arguments)
            ->assertStructuredContent([
                'workout_id' => 1,
                'save_status' => 'created',
                'idempotency_key' => $arguments['idempotency_key'],
            ]);

        NextRepServer::actingAs($user)
            ->tool(SubmitWorkoutSession::class, $arguments)
            ->assertStructuredContent([
                'workout_id' => 1,
                'save_status' => 'already_saved',
                'idempotency_key' => $arguments['idempotency_key'],
            ]);

        $this->assertDatabaseCount('workouts', 1);
        $this->assertDatabaseCount('workout_entries', 1);
    }

    public function test_write_tool_rejects_a_read_only_token(): void
    {
        $user = User::factory()->create();
        $this->withScopes($user, ['mcp:read']);

        NextRepServer::actingAs($user)
            ->tool(SubmitWorkoutSession::class)
            ->assertSee('does not have the mcp:write scope');
    }

    public function test_field_note_append_is_idempotent_and_preserves_the_journal(): void
    {
        config(['services.gym_ralph_field_notes.token' => 'github-token']);
        $user = User::factory()->create();
        $this->withScopes($user, ['mcp:write']);
        $original = "# Gym Ralph V2 Field Notes\n\nExisting content.\n";

        Http::fake([
            'https://api.github.com/repos/davidoliver1984/nextrep-unified/contents/docs/GYM_RALPH_V2_FIELD_NOTES.md*' => Http::sequence()
                ->push(['sha' => 'file-before', 'content' => base64_encode($original)])
                ->push(['commit' => ['sha' => 'commit-after']], 200),
        ]);

        $arguments = $this->fieldNoteArguments();
        $firstResponse = NextRepServer::actingAs($user)
            ->tool(AppendFieldNote::class, $arguments);
        $noteId = (string) $user->fieldNotes()->sole()->public_id;
        $firstResponse
            ->assertStructuredContent([
                'note_id' => $noteId,
                'save_status' => 'created',
                'sync_status' => 'synced',
                'github_commit_sha' => 'commit-after',
            ]);

        NextRepServer::actingAs($user)
            ->tool(AppendFieldNote::class, $arguments)
            ->assertStructuredContent([
                'note_id' => $noteId,
                'save_status' => 'already_saved',
                'sync_status' => 'synced',
                'github_commit_sha' => 'commit-after',
            ]);

        $this->assertDatabaseCount('field_notes', 1);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) use ($original) {
            if ($request->method() !== 'PUT') {
                return false;
            }

            $markdown = base64_decode($request['content'], true);

            return str_starts_with($markdown, rtrim($original))
                && str_contains($markdown, '<!-- nextrep-gym-ralph-field-note:')
                && str_contains($markdown, '### 2026-11-30 — Repository writes trigger handoffs')
                && $request['sha'] === 'file-before';
        });
    }

    public function test_field_note_sync_retries_a_concurrent_github_update(): void
    {
        config(['services.gym_ralph_field_notes.token' => 'github-token']);
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['mcp:write']);

        Http::fake([
            'https://api.github.com/repos/davidoliver1984/nextrep-unified/contents/docs/GYM_RALPH_V2_FIELD_NOTES.md*' => Http::sequence()
                ->push(['sha' => 'stale-sha', 'content' => base64_encode("# Journal\n")])
                ->push(['message' => 'conflict'], 409)
                ->push(['sha' => 'fresh-sha', 'content' => base64_encode("# Journal\n\nConcurrent entry.\n")])
                ->push(['commit' => ['sha' => 'retry-commit']], 200),
        ]);

        $this->postJson('/api/integrations/chatgpt/field-notes', $this->fieldNoteArguments())
            ->assertCreated()
            ->assertJsonPath('sync_status', 'synced')
            ->assertJsonPath('github_commit_sha', 'retry-commit');

        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['sha'] === 'fresh-sha'
            && str_contains(base64_decode($request['content'], true), 'Concurrent entry.'));
    }

    public function test_field_notes_are_scoped_to_the_authenticated_user(): void
    {
        config(['services.gym_ralph_field_notes.token' => null]);
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($owner, ['mcp:write']);
        $this->postJson('/api/integrations/chatgpt/field-notes', $this->fieldNoteArguments())
            ->assertCreated()
            ->assertJsonPath('sync_status', 'pending')
            ->assertJsonPath('github_commit_sha', null)
            ->assertJsonPath('note_id', fn ($value) => is_string($value) && $value !== '');

        Sanctum::actingAs($other, ['mcp:read']);
        $this->getJson('/api/integrations/chatgpt/field-notes')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('canonical_journal.repository', 'davidoliver1984/nextrep-unified')
            ->assertJsonPath('canonical_journal.path', 'docs/GYM_RALPH_V2_FIELD_NOTES.md');
    }

    public function test_chatgpt_api_routes_enforce_scopes_and_report_idempotency(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        $arguments = [
            'idempotency_key' => 'gym-ralph-api-route-test',
            'title' => 'API route workout',
            'date' => '2026-11-30',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => 3,
                'reps' => 5,
                'weight' => 100,
            ]],
        ];

        Sanctum::actingAs($user, ['mcp:read']);
        $this->postJson('/api/integrations/chatgpt/workouts', $arguments)
            ->assertForbidden();

        Sanctum::actingAs($user, ['mcp:write']);
        $this->postJson('/api/integrations/chatgpt/workouts', $arguments)
            ->assertCreated()
            ->assertJsonPath('save_status', 'created')
            ->assertJsonPath('data.id', 1);

        $this->postJson('/api/integrations/chatgpt/workouts', $arguments)
            ->assertOk()
            ->assertJsonPath('save_status', 'already_saved')
            ->assertJsonPath('data.id', 1);
    }

    public function test_scoped_chatgpt_tokens_can_be_issued_from_artisan(): void
    {
        $user = User::factory()->create(['email' => 'athlete@example.com']);

        $exitCode = Artisan::call('nextrep:issue-chatgpt-token', [
            'email' => 'athlete@example.com',
        ]);

        $this->assertSame(0, $exitCode);
        $token = $user->tokens()->sole();
        $this->assertSame(['mcp:read', 'mcp:write'], $token->abilities);
        $this->assertNotNull($token->expires_at);
    }

    private function withScopes(User $user, array $scopes): void
    {
        $token = new PersonalAccessToken;
        $token->abilities = $scopes;
        $user->withAccessToken($token);
    }

    private function fieldNoteArguments(): array
    {
        return [
            'date' => '2026-11-30',
            'title' => 'Repository writes trigger handoffs',
            'category' => 'integration-workflow',
            'observed_behaviour' => 'Direct repository writes trigger a Codex handoff.',
            'expected_behaviour' => 'Gym Ralph can append through its scoped connector.',
            'impact' => 'Product observations cannot be captured inside the coaching conversation.',
            'evidence_and_record_ids' => 'Repository davidoliver1984/nextrep-unified; canonical journal path.',
            'proposed_v2_improvement' => 'Expose dedicated read and append tools backed by NextRep.',
            'acceptance_criteria' => 'The append returns a note ID or commit SHA and a retry creates no duplicate.',
            'status' => 'implemented',
            'idempotency_key' => 'gym-ralph-field-notes-tools-2026-11-30-v1',
        ];
    }
}
