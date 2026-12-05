<?php

namespace App\Services;

use App\Actions\Journals\UpsertJournalForDate;
use App\Models\Exercise;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutEntry;
use App\Models\WorkoutTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GymRalphIntegration
{
    public function __construct(private readonly UpsertJournalForDate $upsertJournalForDate) {}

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
            'journal_id' => $workout->journal_id !== null ? (int) $workout->journal_id : null,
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

    public function serializeTemplate(WorkoutTemplate $template): array
    {
        $template->loadMissing('entries.exercise');

        return [
            'template_id' => (int) $template->id,
            'title' => $template->title,
            'description' => $template->description,
            'entries' => $template->entries->map(fn ($entry) => [
                'entry_id' => (int) $entry->id,
                'exercise_id' => (int) $entry->exercise_id,
                'exercise_name' => $entry->exercise?->exercise_name,
                'sets' => (int) $entry->sets,
                'repetitions' => (int) $entry->reps,
                'weight' => (float) $entry->weight,
                'notes' => $entry->notes,
            ])->values()->all(),
            'created_at' => $template->created_at?->toISOString(),
            'updated_at' => $template->updated_at?->toISOString(),
        ];
    }

    public function saveWorkout(User $user, array $data, ?Workout $workout = null): array
    {
        return DB::transaction(function () use ($user, $data, $workout) {
            $creating = $workout === null;
            $workoutDate = $data['date'] ?? $workout?->date?->toDateString();
            $journal = null;
            if ($workoutDate !== null) {
                $journalData = ['date' => $workoutDate];
                $journalNotes = $data['notes'] ?? $workout?->notes;
                $existingJournal = $user->journals()->whereDate('date', $workoutDate)->first();
                if (blank($existingJournal?->notes) && filled($journalNotes)) {
                    $journalData['notes'] = $journalNotes;
                }
                $journal = $this->upsertJournalForDate->handle($user, $journalData);
            }
            $attributes = Arr::only($data, [
                'title', 'date', 'started_at', 'finished_at', 'duration_seconds', 'timezone',
                'training_phase', 'workout_template_id', 'status', 'notes', 'recovery_observations',
                'energy_level', 'difficulty', 'source', 'idempotency_key',
            ]);
            if ($journal !== null) {
                $attributes['journal_id'] = $journal->id;
            }

            if ($creating) {
                $workout = $user->workouts()->firstOrCreate(
                    ['idempotency_key' => $data['idempotency_key']],
                    Arr::except($attributes, ['idempotency_key']),
                );
                if (! $workout->wasRecentlyCreated) {
                    if ($journal !== null && $workout->journal_id === null) {
                        $workout->update(['journal_id' => $journal->id]);
                    }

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

            $entriesCompleted = ($data['status'] ?? $workout->status ?? 'completed') === 'completed';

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
                        'completed' => $entriesCompleted,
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
                $this->refreshLegacySummary($entry, $entriesCompleted);
            }

            foreach ($workout->entries as $entry) {
                $this->refreshLegacySummary($entry, $entriesCompleted);
            }

            return ['workout' => $workout->fresh(), 'status' => $creating ? 'created' : 'updated'];
        });
    }

    public function resolveExercises(User $user, array $names = [], int $limit = 5, array $exerciseIds = []): array
    {
        $explicit = collect($exerciseIds)->map(function (int $exerciseId) use ($user) {
            $exercise = $this->candidateQuery($user)->find($exerciseId);

            return [
                'query' => (string) $exerciseId,
                'resolved' => $exercise !== null,
                'match_type' => $exercise === null ? 'none' : 'explicit_id',
                'reason' => $exercise === null ? 'No exercise exists with that ID.' : 'Explicit canonical exercise ID supplied.',
                'confidence' => $exercise === null ? 0.0 : 1.0,
                'candidates' => $exercise === null ? [] : [$this->serializeExercise($exercise)],
            ];
        });

        $resolvedNames = collect($names)->map(function (string $name) use ($user, $limit) {
            $normalized = $this->normalize($name);
            $terms = collect(explode(' ', $normalized))->filter(fn ($term) => strlen($term) >= 2)->values();

            $athleteAliases = $user->exerciseAliases()
                ->with(['exercise.aliases'])
                ->where('normalized_alias', $normalized)
                ->get()
                ->map(fn ($alias) => $this->candidateQuery($user)->find($alias->exercise_id))
                ->filter();

            if ($athleteAliases->isNotEmpty()) {
                return $this->resolution(
                    $name,
                    $athleteAliases,
                    'athlete_alias',
                    'Confirmed athlete-specific alias.',
                    1.0,
                );
            }

            $canonical = $this->candidateQuery($user)
                ->whereRaw('LOWER(TRIM(exercise_name)) = ?', [$normalized])
                ->whereRaw("LOWER(exercise_name) NOT LIKE '%deprecated%'")
                ->orderByDesc('athlete_usage_count')
                ->get();

            if ($canonical->isNotEmpty()) {
                return $this->resolution($name, $canonical, 'exact_canonical', 'Exact active canonical name.', 1.0);
            }

            $aliases = $this->candidateQuery($user)
                ->whereHas('aliases', fn ($query) => $query->where('normalized_alias', $normalized))
                ->whereRaw("LOWER(exercise_name) NOT LIKE '%deprecated%'")
                ->orderByDesc('athlete_usage_count')
                ->get();

            if ($aliases->isNotEmpty()) {
                return $this->resolution($name, $aliases, 'exact_global_alias', 'Exact global catalogue alias.', 0.98);
            }

            $normalizedMatches = $this->candidateQuery($user)
                ->whereRaw("LOWER(exercise_name) NOT LIKE '%deprecated%'")
                ->get()
                ->filter(fn (Exercise $exercise) => $this->normalize($exercise->exercise_name) === $normalized)
                ->sortByDesc('athlete_usage_count')
                ->values();

            if ($normalizedMatches->isNotEmpty()) {
                return $this->resolution($name, $normalizedMatches, 'normalized_name', 'Canonical name matched after punctuation, plural and abbreviation normalisation.', 0.95);
            }

            $candidates = $this->candidateQuery($user)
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
                ->whereRaw("LOWER(exercise_name) NOT LIKE '%deprecated%'")
                ->orderByDesc('alias_match_count')
                ->orderByDesc('athlete_usage_count')
                ->limit($limit)
                ->get();

            return [
                'query' => $name,
                'resolved' => false,
                'match_type' => $candidates->isEmpty() ? 'none' : 'fuzzy',
                'reason' => $candidates->isEmpty()
                    ? 'No active exercise matched the supplied name.'
                    : 'Possible matches only; explicit confirmation is required.',
                'confidence' => 0.0,
                'candidates' => $candidates->map(fn (Exercise $exercise) => $this->serializeExercise($exercise))->all(),
            ];
        });

        return $explicit->concat($resolvedNames)->values()->all();
    }

    public function serializeExercise(Exercise $exercise): array
    {
        return [
            'exercise_id' => (int) $exercise->id,
            'canonical_name' => $exercise->exercise_name,
            'aliases' => $exercise->aliases->pluck('alias')->values()->all(),
            'muscle_group' => $exercise->muscle_group,
            'equipment_type' => $exercise->equipment_type,
            'deprecated' => str_contains(strtolower($exercise->exercise_name), 'deprecated'),
            'historical_usage' => [
                'performance_count' => (int) ($exercise->athlete_usage_count ?? 0),
                'last_performed_on' => $exercise->athlete_last_used_at,
            ],
        ];
    }

    public function normalize(string $name): string
    {
        $value = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->toString();
        $tokens = collect(explode(' ', $value))->map(fn ($token) => match ($token) {
            'db' => 'dumbbell',
            'flys', 'flies' => 'fly',
            'pushdowns' => 'pushdown',
            'pullovers' => 'pullover',
            'dips' => 'dip',
            'rows' => 'row',
            'shrugs' => 'shrug',
            'farmers' => 'farmer',
            default => $token,
        });

        return $tokens->implode(' ');
    }

    private function candidateQuery(User $user): Builder
    {
        return Exercise::query()
            ->with('aliases')
            ->withCount(['workoutEntries as athlete_usage_count' => fn ($query) => $query->whereHas('workout', fn ($query) => $query->where('user_id', $user->id))])
            ->addSelect(['athlete_last_used_at' => Workout::query()
                ->select('workouts.date')
                ->join('workout_entries', 'workout_entries.workout_id', '=', 'workouts.id')
                ->whereColumn('workout_entries.exercise_id', 'exercises.id')
                ->where('workouts.user_id', $user->id)
                ->orderByDesc('workouts.date')
                ->limit(1),
            ]);
    }

    private function resolution(
        string $query,
        $candidates,
        string $matchType,
        string $reason,
        float $confidence,
    ): array {
        return [
            'query' => $query,
            'resolved' => $candidates->count() === 1,
            'match_type' => $matchType,
            'reason' => $candidates->count() === 1 ? $reason : 'Several confirmed candidates matched; choose explicitly.',
            'confidence' => $candidates->count() === 1 ? $confidence : 0.0,
            'candidates' => $candidates
                ->map(fn (Exercise $exercise) => $this->serializeExercise($exercise))
                ->values()
                ->all(),
        ];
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

    private function refreshLegacySummary(WorkoutEntry $entry, bool $completed): void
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
            'completed' => $completed,
        ]);
    }
}
