<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\NextRepServer;
use App\Mcp\Tools\GetCurrentTrainingProgramme;
use App\Mcp\Tools\SubmitWorkoutSession;
use App\Models\Exercise;
use App\Models\User;
use App\Models\WorkoutTemplate;
use App\Models\WorkoutTemplateEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

    public function test_the_http_server_advertises_the_two_poc_tools(): void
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
            ->assertJsonPath('result.tools.1.name', 'submit_workout_session')
            ->assertJsonPath('result.tools.1.annotations.idempotentHint', true)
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
}
