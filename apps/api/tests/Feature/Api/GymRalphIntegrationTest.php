<?php

namespace Tests\Feature\Api;

use App\Actions\WorkoutSets\BackfillLegacyWorkoutSets;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GymRalphIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_training_templates_can_be_created_amended_and_deleted_safely(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $press = Exercise::factory()->create(['exercise_name' => 'Incline Dumbbell Press']);
        $row = Exercise::factory()->create(['exercise_name' => 'Chest Supported Row']);
        $otherTemplate = $other->workoutTemplates()->create(['title' => 'Private template']);
        Sanctum::actingAs($user, ['mcp:write']);

        $created = $this->postJson('/api/integrations/chatgpt/templates', [
            'confirmed' => true,
            'title' => 'Upper A',
            'description' => 'Primary upper session',
            'entries' => [[
                'exercise_id' => $press->id,
                'sets' => 3,
                'repetitions' => 8,
                'weight' => 30,
                'notes' => 'Per hand',
            ]],
        ])->assertCreated()
            ->assertJsonPath('save_status', 'created')
            ->assertJsonPath('data.entries.0.exercise_id', $press->id)
            ->assertJsonPath('data.entries.0.repetitions', 8)
            ->assertJsonPath('data.entries.0.entry_id', fn ($id) => is_int($id) && $id > 0);

        $templateId = $created->json('template_id');
        $this->patchJson("/api/integrations/chatgpt/templates/{$templateId}", [
            'confirmed' => true,
            'title' => 'Upper A revised',
            'entries' => [[
                'exercise_id' => $row->id,
                'sets' => 4,
                'repetitions' => 10,
                'weight' => 45,
            ]],
        ])->assertOk()
            ->assertJsonPath('template_id', $templateId)
            ->assertJsonPath('save_status', 'updated')
            ->assertJsonPath('data.title', 'Upper A revised')
            ->assertJsonPath('data.entries.0.exercise_id', $row->id)
            ->assertJsonCount(1, 'data.entries');

        $this->patchJson("/api/integrations/chatgpt/templates/{$otherTemplate->id}", [
            'confirmed' => true,
            'title' => 'Not allowed',
        ])->assertNotFound();
        $this->deleteJson("/api/integrations/chatgpt/templates/{$otherTemplate->id}", [
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('save_status', 'already_deleted');

        $this->deleteJson("/api/integrations/chatgpt/templates/{$templateId}")
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->deleteJson("/api/integrations/chatgpt/templates/{$templateId}", [
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('save_status', 'deleted');
        $this->deleteJson("/api/integrations/chatgpt/templates/{$templateId}", [
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('save_status', 'already_deleted');

        $this->assertDatabaseMissing('workout_templates', ['id' => $templateId]);
        $this->assertDatabaseHas('workout_templates', ['id' => $otherTemplate->id, 'user_id' => $other->id]);
    }

    public function test_it_preserves_distinct_and_timed_sets_and_is_idempotent(): void
    {
        $user = User::factory()->create();
        $press = Exercise::factory()->create(['exercise_name' => 'Incline Dumbbell Press']);
        $carry = Exercise::factory()->create(['exercise_name' => 'Farmer Carry']);
        Sanctum::actingAs($user, ['mcp:write']);

        $payload = [
            'confirmed' => true,
            'idempotency_key' => 'gym-ralph-heavy-push-example',
            'title' => 'Heavy Push',
            'date' => '2026-11-30',
            'timezone' => 'Europe/London',
            'notes' => 'First session following the cut.',
            'source' => 'gym_ralph',
            'entries' => [
                [
                    'exercise_id' => $press->id,
                    'notes' => 'Painless tweak on set two.',
                    'sets' => [
                        ['weight' => 26, 'weight_convention' => 'per_hand', 'repetitions' => 11],
                        ['weight' => 26, 'weight_convention' => 'per_hand', 'repetitions' => 6, 'termination_reason' => 'stopped_voluntarily'],
                    ],
                ],
                [
                    'exercise_id' => $carry->id,
                    'sets' => [[
                        'weight' => 24,
                        'weight_convention' => 'per_hand',
                        'duration_seconds' => 85,
                    ]],
                ],
            ],
        ];

        $response = $this->postJson('/api/integrations/chatgpt/workouts/v2', $payload)
            ->assertCreated()
            ->assertJsonPath('save_status', 'created')
            ->assertJsonPath('data.journal_id', fn ($journalId) => is_int($journalId) && $journalId > 0)
            ->assertJsonPath('data.entries.0.sets.0.repetitions', 11)
            ->assertJsonPath('data.entries.0.sets.1.repetitions', 6)
            ->assertJsonPath('data.entries.1.sets.0.duration_seconds', 85)
            ->assertJsonPath('data.entries.1.sets.0.repetitions', null);

        $workoutId = $response->json('workout_id');
        $this->postJson('/api/integrations/chatgpt/workouts/v2', $payload)
            ->assertOk()
            ->assertJsonPath('workout_id', $workoutId)
            ->assertJsonPath('save_status', 'already_saved');

        $this->assertDatabaseCount('workouts', 1);
        $this->assertDatabaseCount('journals', 1);
        $this->assertDatabaseHas('journals', [
            'user_id' => $user->id,
            'date' => '2026-11-30 00:00:00',
            'notes' => 'First session following the cut.',
        ]);
        $this->assertDatabaseHas('workouts', ['id' => $workoutId, 'journal_id' => $response->json('data.journal_id')]);
        $this->assertDatabaseHas('workout_entries', ['workout_id' => $workoutId, 'completed' => true]);
        $this->assertDatabaseCount('workout_sets', 3);
    }

    public function test_planned_workout_entries_remain_incomplete_until_the_session_is_completed(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        Sanctum::actingAs($user, ['mcp:write']);

        $response = $this->postJson('/api/integrations/chatgpt/workouts/v2', [
            'confirmed' => true,
            'idempotency_key' => 'gym-ralph-planned-workout-status',
            'title' => 'Planned session',
            'date' => '2026-12-01',
            'status' => 'planned',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => [
                    ['weight' => 50, 'repetitions' => 8],
                    ['weight' => 50, 'repetitions' => 8],
                ],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'planned');

        $workoutId = $response->json('workout_id');
        $this->assertDatabaseHas('workout_entries', [
            'workout_id' => $workoutId,
            'completed' => false,
        ]);

        $this->patchJson("/api/integrations/chatgpt/workouts/{$workoutId}", [
            'confirmed' => true,
            'status' => 'completed',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('workout_entries', [
            'workout_id' => $workoutId,
            'completed' => true,
        ]);
    }

    public function test_workout_notes_do_not_overwrite_existing_journal_notes(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        $journal = $user->journals()->create([
            'date' => '2026-11-30',
            'notes' => 'Athlete-authored daily note.',
        ]);
        Sanctum::actingAs($user, ['mcp:write']);

        $this->postJson('/api/integrations/chatgpt/workouts/v2', [
            'confirmed' => true,
            'idempotency_key' => 'gym-ralph-preserve-journal-notes',
            'title' => 'Heavy Push',
            'date' => '2026-11-30',
            'notes' => 'Workout-specific coaching note.',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => [['weight' => 50, 'repetitions' => 5]],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.journal_id', $journal->id);

        $this->assertSame('Athlete-authored daily note.', $journal->fresh()->notes);
    }

    public function test_an_idempotent_retry_repairs_a_missing_journal_link(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        $workout = Workout::factory()->for($user)->create([
            'date' => '2026-11-30',
            'journal_id' => null,
            'idempotency_key' => 'gym-ralph-missing-journal',
        ]);
        Sanctum::actingAs($user, ['mcp:write']);

        $this->postJson('/api/integrations/chatgpt/workouts/v2', [
            'confirmed' => true,
            'idempotency_key' => 'gym-ralph-missing-journal',
            'title' => $workout->title,
            'date' => '2026-11-30',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => [['weight' => 50, 'repetitions' => 5]],
            ]],
        ])->assertOk()
            ->assertJsonPath('save_status', 'already_saved')
            ->assertJsonPath('data.journal_id', fn ($journalId) => is_int($journalId) && $journalId > 0);

        $this->assertDatabaseCount('workouts', 1);
        $this->assertDatabaseCount('journals', 1);
        $this->assertNotNull($workout->fresh()->journal_id);
    }

    public function test_history_resolution_and_amendment_are_scoped_to_the_athlete(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $exercise = Exercise::factory()->create(['exercise_name' => 'Incline Dumbbell Press']);
        $alias = new ExerciseAlias(['alias' => 'Incline DB', 'normalized_alias' => 'incline dumbbell']);
        $exercise->aliases()->save($alias);
        $workout = Workout::factory()->for($user)->create(['date' => '2026-11-30']);
        $entry = WorkoutEntry::factory()->for($workout)->for($exercise)->create();
        $entry->setRecords()->create(['set_number' => 1, 'weight' => 26, 'repetitions' => 11]);
        Workout::factory()->for($other)->create(['date' => '2026-11-30']);

        Sanctum::actingAs($user, ['mcp:read', 'mcp:write']);
        $this->postJson('/api/integrations/chatgpt/exercises/resolve', ['names' => ['Incline DB']])
            ->assertOk()
            ->assertJsonPath('data.0.resolved', true)
            ->assertJsonPath('data.0.match_type', 'exact_global_alias')
            ->assertJsonPath('data.0.candidates.0.exercise_id', $exercise->id);

        $freeBench = Exercise::factory()->create(['exercise_name' => 'Bench Press']);
        $smithBench = Exercise::factory()->create(['exercise_name' => 'Smith machine bench press']);
        $this->putJson('/api/integrations/chatgpt/exercise-aliases', [
            'alias' => 'bench press',
            'exercise_id' => $smithBench->id,
            'confirmed' => true,
            'notes' => 'Established athlete convention.',
        ])->assertCreated()
            ->assertJsonPath('save_status', 'created')
            ->assertJsonPath('data.exercise.exercise_id', $smithBench->id);

        $this->postJson('/api/integrations/chatgpt/exercises/resolve', ['names' => ['bench press']])
            ->assertOk()
            ->assertJsonPath('data.0.resolved', true)
            ->assertJsonPath('data.0.match_type', 'athlete_alias')
            ->assertJsonPath('data.0.confidence', 1)
            ->assertJsonPath('data.0.candidates.0.exercise_id', $smithBench->id)
            ->assertJsonMissing(['exercise_id' => $freeBench->id]);

        $this->postJson('/api/integrations/chatgpt/exercises/resolve', ['exercise_ids' => [$freeBench->id]])
            ->assertOk()
            ->assertJsonPath('data.0.match_type', 'explicit_id')
            ->assertJsonPath('data.0.candidates.0.exercise_id', $freeBench->id);

        $this->postJson('/api/integrations/chatgpt/exercises/resolve', ['names' => ['Incline Dumbbell Press']])
            ->assertOk()
            ->assertJsonPath('data.0.resolved', true)
            ->assertJsonPath('data.0.match_type', 'exact_canonical')
            ->assertJsonPath('data.0.candidates.0.exercise_id', $exercise->id);

        $this->getJson('/api/integrations/chatgpt/workouts?date=2026-11-30')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.workout_id', $workout->id);

        $setId = $entry->setRecords()->sole()->id;
        $this->patchJson("/api/integrations/chatgpt/workouts/{$workout->id}", [
            'confirmed' => true,
            'entries' => [[
                'entry_id' => $entry->id,
                'exercise_id' => $exercise->id,
                'sets' => [[
                    'set_id' => $setId,
                    'weight' => 28,
                    'repetitions' => 8,
                ]],
            ]],
        ])->assertOk()
            ->assertJsonPath('save_status', 'updated')
            ->assertJsonPath('data.entries.0.sets.0.weight', 28);

        $this->assertDatabaseHas('workout_sets', ['id' => $setId, 'weight' => 28, 'repetitions' => 8]);
    }

    public function test_workout_writes_require_explicit_confirmation(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        Sanctum::actingAs($user, ['mcp:write']);

        $payload = [
            'idempotency_key' => 'unconfirmed-gym-ralph-session',
            'title' => 'Unconfirmed session',
            'date' => '2026-11-30',
            'entries' => [[
                'exercise_id' => $exercise->id,
                'sets' => [['weight' => 50, 'repetitions' => 5]],
            ]],
        ];

        $this->postJson('/api/integrations/chatgpt/workouts/v2', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmed');
        $this->assertDatabaseCount('workouts', 0);

        $workout = Workout::factory()->for($user)->create(['title' => 'Original title']);
        $this->patchJson("/api/integrations/chatgpt/workouts/{$workout->id}", [
            'title' => 'Changed without confirmation',
        ])->assertUnprocessable()->assertJsonValidationErrors('confirmed');

        $this->assertDatabaseHas('workouts', [
            'id' => $workout->id,
            'title' => 'Original title',
        ]);
    }

    public function test_body_measurements_and_daily_activity_are_idempotent_or_updated(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['mcp:write']);

        $measurement = [
            'idempotency_key' => 'waist-2026-11-30-morning',
            'measured_at' => '2026-11-30T08:00:00+00:00',
            'type' => 'waist',
            'value' => 30.25,
            'unit' => 'in',
        ];
        $this->postJson('/api/integrations/chatgpt/measurements', $measurement)
            ->assertCreated()->assertJsonPath('save_status', 'created');
        $this->postJson('/api/integrations/chatgpt/measurements', $measurement)
            ->assertOk()->assertJsonPath('save_status', 'already_saved');

        $this->putJson('/api/integrations/chatgpt/daily-activity', ['date' => '2026-11-30', 'steps' => 5000])
            ->assertCreated()->assertJsonPath('save_status', 'created');
        $this->putJson('/api/integrations/chatgpt/daily-activity', ['date' => '2026-11-30', 'steps' => 8000])
            ->assertOk()->assertJsonPath('save_status', 'updated');

        $bodyweight = [
            'idempotency_key' => 'bodyweight-2026-11-30-morning',
            'measured_at' => '2026-11-30T08:00:00+00:00',
            'type' => 'bodyweight',
            'value' => 172.0,
            'unit' => 'lb',
        ];
        $this->postJson('/api/integrations/chatgpt/measurements', $bodyweight)
            ->assertCreated()
            ->assertJsonPath('save_status', 'created')
            ->assertJsonPath('data.source', 'nextrep_journal');
        $this->postJson('/api/integrations/chatgpt/measurements', $bodyweight)
            ->assertOk()->assertJsonPath('save_status', 'already_saved');

        Sanctum::actingAs($user, ['mcp:read']);
        $this->getJson('/api/integrations/chatgpt/measurements?type=waist&from=2026-11-01')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.value', 30.25);
        $this->getJson('/api/integrations/chatgpt/measurements?type=bodyweight&from=2026-11-01')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.value', 172)
            ->assertJsonPath('data.0.source', 'nextrep_journal');
        $this->getJson('/api/integrations/chatgpt/daily-activity?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.steps', 8000)
            ->assertJsonPath('data.0.source', 'nextrep_journal');

        $this->assertDatabaseCount('body_measurements', 1);
        $this->assertDatabaseCount('daily_activities', 0);
        $this->assertDatabaseHas('journals', [
            'user_id' => $user->id,
            'date' => '2026-11-30 00:00:00',
            'weight' => 172,
            'steps' => 8000,
        ]);
    }

    public function test_legacy_grouped_entries_receive_stable_set_identifiers(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create();
        $workout = Workout::factory()->for($user)->create();
        $entry = WorkoutEntry::factory()->for($workout)->for($exercise)->create([
            'sets' => 2,
            'reps' => 8,
            'weight' => 65,
        ]);

        $created = app(BackfillLegacyWorkoutSets::class)->handle();

        $this->assertSame(2, $created);
        $sets = $entry->setRecords()->get();
        $this->assertCount(2, $sets);
        $this->assertNotNull($sets[0]->id);
        $this->assertNotNull($sets[1]->id);
        $this->assertTrue((bool) $sets[0]->legacy_grouped);
        $this->assertSame(65.0, (float) $sets[0]->weight);
        $this->assertSame(8, $sets[0]->repetitions);

        $this->assertSame(0, app(BackfillLegacyWorkoutSets::class)->handle());
    }
}
