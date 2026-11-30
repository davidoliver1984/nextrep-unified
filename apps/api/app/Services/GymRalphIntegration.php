<?php

namespace App\Services;

use App\Models\Exercise;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GymRalphIntegration
{
    public function workoutQuery(User $user): Builder
    {
        return Workout::query()
            ->where('user_id', $user->id)
            ->with(['entries' => fn ($query) => $query->orderBy('position')->orderBy('id'), 'entries.exercise.aliases', 'entries.setRecords']);
    }

    public function serializeWorkout(Workout $workout): array
    {
        $workout->loadMissing(['entries.exercise.aliases', 'entries.setRecords']);

        return [
            'workout_id' => (int) $workout->id,
            'title' => $workout->title,
            'date' => $workout->date?->toDateString(),
            'started_at' => $workout->started_at,
            'finished_at' => $workout->finished_at,
            'duration_seconds' => $workout->duration_seconds,
            'timezone' => $workout->timezone,
            'training_phase' => $workout->training_phase,
            'programme_id' => $workout->workout_template_id,
            'status' => $workout->status,
            'notes' => $workout->notes,
            'recovery_observations' => $workout->recovery_observations,
            'energy_level' => $workout->energy_level,
            'difficulty' => $workout->difficulty,
            'source' => $workout->source,
            'idempotency_key' => $workout->idempotency_key,
            'entries' => $workout->entries->map(fn (WorkoutEntry $entry) => $this->serializeEntry($entry))->values()->all(),
            'created_at' => $workout->created_at?->toISOString(),
            'updated_at' => $workout->updated_at?->toISOString(),
        ];
    }

    public function saveWorkout(User $user, array $data, ?Workout $workout = null): array
    {
        return DB::transaction(function () use ($user, $data, $workout) {
            $creating = $workout === null;
            $attributes = Arr::only($data, [
                'title', 'date', 'started_at', 'finished_at', 'duration_seconds', 'timezone',
                'training_phase', 'workout_template_id', 'status', 'notes', 'recovery_observations',
                'energy_level', 'difficulty', 'source', 'idempotency_key',
            ]);

            if ($creating) {
                $workout = $user->workouts()->firstOrCreate(
                    ['idempotency_key' => $data['idempotency_key']],
                    Arr::except($attributes, ['idempotency_key']),
                );
                if (! $workout->wasRecentlyCreated) {
                    return ['workout' => $workout, 'status' => 'already_saved'];
                }
            } else {
                $workout->update(Arr::except($attributes, ['idempotency_key']));
            }

            if (! empty($data['delete_set_ids'])) {
                DB::table('workout_sets')
                    ->whereIn('id', $data['delete_set_ids'])
                    ->whereIn('workout_entry_id', $workout->entries()->select('id'))
                    ->delete();
            }
            if (! empty($data['delete_entry_ids'])) {
                $workout->entries()->whereIn('id', $data['delete_entry_ids'])->delete();
            }
            if (($data['replace_entries'] ?? false) && array_key_exists('entries', $data)) {
                $workout->entries()->delete();
            }

            foreach ($data['entries'] ?? [] as $position => $entryData) {
                $entry = isset($entryData['entry_id'])
                    ? $workout->entries()->findOrFail($entryData['entry_id'])
                    : $workout->entries()->create([
                        'exercise_id' => $entryData['exercise_id'],
                        'position' => $entryData['position'] ?? $position + 1,
                        'sets' => max(1, count($entryData['sets'] ?? [])),
                        'reps' => 0,
                        'weight' => 0,
                        'notes' => $entryData['notes'] ?? null,
                        'completed' => true,
                    ]);

                $entry->update(Arr::only($entryData, ['exercise_id', 'position', 'notes']));
                foreach ($entryData['sets'] ?? [] as $setPosition => $setData) {
                    $setAttributes = Arr::except($setData, ['set_id']);
                    $setAttributes['set_number'] ??= $setPosition + 1;
                    if (isset($setData['set_id'])) {
                        $entry->setRecords()->findOrFail($setData['set_id'])->update($setAttributes);
                    } else {
                        $entry->setRecords()->create($setAttributes);
                    }
                }
                $this->refreshLegacySummary($entry);
            }

            foreach ($workout->entries as $entry) {
                $this->refreshLegacySummary($entry);
            }

            return ['workout' => $workout->fresh(), 'status' => $creating ? 'created' : 'updated'];
        });
    }

    public function resolveExercises(User $user, array $names, int $limit = 5): array
    {
        return collect($names)->map(function (string $name) use ($user, $limit) {
            $normalized = $this->normalize($name);
            $terms = collect(explode(' ', $normalized))->filter(fn ($term) => strlen($term) >= 2)->values();

            $query = fn () => Exercise::query()
                ->with('aliases')
                ->withCount(['workoutEntries as athlete_usage_count' => fn ($query) => $query->whereHas('workout', fn ($query) => $query->where('user_id', $user->id))]);

            $canonical = $query()
                ->whereRaw('LOWER(TRIM(exercise_name)) = ?', [$normalized])
                ->orderByDesc('athlete_usage_count')
                ->get();

            if ($canonical->isNotEmpty()) {
                return [
                    'query' => $name,
                    'resolved' => $canonical->count() === 1,
                    'match_type' => 'exact_canonical',
                    'candidates' => $canonical
                        ->map(fn (Exercise $exercise) => $this->serializeExercise($exercise))
                        ->all(),
                ];
            }

            $aliases = $query()
                ->whereHas('aliases', fn ($query) => $query->where('normalized_alias', $normalized))
                ->orderByDesc('athlete_usage_count')
                ->get();

            if ($aliases->isNotEmpty()) {
                return [
                    'query' => $name,
                    'resolved' => $aliases->count() === 1,
                    'match_type' => 'exact_alias',
                    'candidates' => $aliases
                        ->map(fn (Exercise $exercise) => $this->serializeExercise($exercise))
                        ->all(),
                ];
            }

            $candidates = $query()
                ->withCount(['aliases as alias_match_count' => function ($query) use ($terms) {
                    $query->where(function ($query) use ($terms) {
                        foreach ($terms as $term) {
                            $query->orWhere('normalized_alias', 'like', "%{$term}%");
                        }
                    });
                }])
                ->where(function ($query) use ($normalized, $terms) {
                    $query->whereRaw('LOWER(exercise_name) = ?', [$normalized])
                        ->orWhereHas('aliases', fn ($query) => $query->where('normalized_alias', $normalized));
                    foreach ($terms as $term) {
                        $query->orWhereRaw('LOWER(exercise_name) LIKE ?', ["%{$term}%"])
                            ->orWhereHas('aliases', fn ($query) => $query->where('normalized_alias', 'like', "%{$term}%"));
                    }
                })
                ->orderByDesc('alias_match_count')
                ->orderByDesc('athlete_usage_count')
                ->limit($limit)
                ->get();

            return [
                'query' => $name,
                'resolved' => false,
                'match_type' => $candidates->isEmpty() ? 'none' : 'fuzzy',
                'candidates' => $candidates->map(fn (Exercise $exercise) => $this->serializeExercise($exercise))->all(),
            ];
        })->all();
    }

    public function serializeExercise(Exercise $exercise): array
    {
        return [
            'exercise_id' => (int) $exercise->id,
            'canonical_name' => $exercise->exercise_name,
            'aliases' => $exercise->aliases->pluck('alias')->values()->all(),
            'muscle_group' => $exercise->muscle_group,
            'equipment_type' => $exercise->equipment_type,
            'usage_count' => (int) ($exercise->athlete_usage_count ?? 0),
        ];
    }

    public function normalize(string $name): string
    {
        return Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->toString();
    }

    private function serializeEntry(WorkoutEntry $entry): array
    {
        $sets = $entry->setRecords->isNotEmpty()
            ? $entry->setRecords->map(fn ($set) => [
                'set_id' => (int) $set->id,
                'set_number' => (int) $set->set_number,
                'weight' => $set->weight,
                'weight_unit' => $set->weight_unit,
                'weight_convention' => $set->weight_convention,
                'repetitions' => $set->repetitions,
                'duration_seconds' => $set->duration_seconds,
                'distance' => $set->distance,
                'distance_unit' => $set->distance_unit,
                'side' => $set->side,
                'set_type' => $set->set_type,
                'rpe' => $set->rpe,
                'rir' => $set->rir,
                'rest_seconds' => $set->rest_seconds,
                'tempo' => $set->tempo,
                'failed_repetitions' => (int) $set->failed_repetitions,
                'partial_repetitions' => (int) $set->partial_repetitions,
                'termination_reason' => $set->termination_reason,
                'range_of_motion_notes' => $set->range_of_motion_notes,
                'notes' => $set->notes,
                'legacy_grouped' => (bool) $set->legacy_grouped,
            ])->all()
            : collect(range(1, max(1, $entry->sets)))->map(fn ($number) => [
                'set_id' => null,
                'set_number' => $number,
                'weight' => (float) $entry->weight,
                'weight_unit' => 'kg',
                'weight_convention' => null,
                'repetitions' => (int) $entry->reps,
                'duration_seconds' => null,
                'distance' => null,
                'distance_unit' => null,
                'side' => null,
                'set_type' => 'working',
                'rpe' => null,
                'rir' => null,
                'rest_seconds' => null,
                'tempo' => null,
                'failed_repetitions' => 0,
                'partial_repetitions' => 0,
                'termination_reason' => null,
                'range_of_motion_notes' => null,
                'notes' => null,
                'legacy_grouped' => true,
            ])->all();

        return [
            'entry_id' => (int) $entry->id,
            'position' => $entry->position,
            'exercise_id' => (int) $entry->exercise_id,
            'exercise_name' => $entry->exercise?->exercise_name,
            'notes' => $entry->notes,
            'sets' => $sets,
        ];
    }

    private function refreshLegacySummary(WorkoutEntry $entry): void
    {
        $sets = $entry->setRecords()->orderBy('set_number')->get();
        if ($sets->isEmpty()) {
            return;
        }

        $working = $sets->where('set_type', '!=', 'warm_up');
        if ($working->isEmpty()) {
            $working = $sets;
        }
        $entry->update([
            'sets' => $sets->count(),
            'reps' => (int) ($working->firstWhere('repetitions', '!=', null)?->repetitions ?? 0),
            'weight' => (float) ($working->firstWhere('weight', '!=', null)?->weight ?? 0),
            'completed' => true,
        ]);
    }
}
