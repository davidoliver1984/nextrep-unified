<?php

namespace App\Http\Controllers\API;

use App\Actions\Journals\UpsertJournalForDate;
use App\Actions\WorkoutTemplates\CreateWorkoutTemplate;
use App\Actions\WorkoutTemplates\DeleteWorkoutTemplate;
use App\Actions\WorkoutTemplates\UpdateWorkoutTemplate;
use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Services\FieldNotes\FieldNoteService;
use App\Services\GymRalphIntegration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GymRalphController extends Controller
{
    public function createTemplate(
        Request $request,
        CreateWorkoutTemplate $action,
        GymRalphIntegration $integration,
    ) {
        $data = $request->validate($this->templateRules(true));
        $template = $action->handle($request->user(), $this->templateData($data));

        return response()->json([
            'template_id' => $template->id,
            'save_status' => 'created',
            'data' => $integration->serializeTemplate($template),
        ], 201);
    }

    public function updateTemplate(
        Request $request,
        int $template,
        UpdateWorkoutTemplate $action,
        GymRalphIntegration $integration,
    ) {
        $model = $request->user()->workoutTemplates()->findOrFail($template);
        $data = $request->validate($this->templateRules(false));

        if (! collect(['title', 'description', 'entries'])->contains(fn ($key) => array_key_exists($key, $data))) {
            throw ValidationException::withMessages([
                'template' => 'At least one template field must be supplied for amendment.',
            ]);
        }

        $model = $action->handle($model, $this->templateData($data));

        return response()->json([
            'template_id' => $model->id,
            'save_status' => 'updated',
            'data' => $integration->serializeTemplate($model),
        ]);
    }

    public function deleteTemplate(
        Request $request,
        int $template,
        DeleteWorkoutTemplate $action,
    ) {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $model = $request->user()->workoutTemplates()->find($template);

        if ($model === null) {
            return response()->json([
                'template_id' => $template,
                'save_status' => 'already_deleted',
            ]);
        }

        $action->handle($model);

        return response()->json([
            'template_id' => $template,
            'save_status' => 'deleted',
        ]);
    }

    public function fieldNotes(Request $request, FieldNoteService $service)
    {
        $data = $request->validate([
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['open', 'accepted', 'implemented', 'rejected'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $notes = $service->query($request->user())
            ->when($data['date'] ?? null, fn ($query, $date) => $query->whereDate('date', $date))
            ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
            ->when($data['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('date')
            ->latest('id')
            ->limit($data['limit'] ?? 50)
            ->get();

        return response()->json([
            'data' => $notes->map(fn ($note) => $service->serialize($note)),
            'count' => $notes->count(),
            'journal' => $service->canonicalJournal(),
            'canonical_journal' => [
                'repository' => config('services.gym_ralph_field_notes.repository'),
                'path' => config('services.gym_ralph_field_notes.path'),
                'branch' => config('services.gym_ralph_field_notes.branch'),
            ],
        ]);
    }

    public function appendFieldNote(Request $request, FieldNoteService $service)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'category' => ['required', 'string', 'min:2', 'max:100'],
            'observed_behaviour' => ['required', 'string', 'max:20000'],
            'expected_behaviour' => ['required', 'string', 'max:20000'],
            'impact' => ['required', 'string', 'max:20000'],
            'evidence_and_record_ids' => ['required', 'string', 'max:20000'],
            'proposed_v2_improvement' => ['required', 'string', 'max:20000'],
            'acceptance_criteria' => ['required', 'string', 'max:20000'],
            'status' => ['required', Rule::in(['open', 'accepted', 'implemented', 'rejected'])],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
        ]);
        $result = $service->append($request->user(), $data);
        $note = $result['note'];

        return response()->json([
            'note_id' => $note->public_id,
            'save_status' => $result['save_status'],
            'sync_status' => $note->sync_status,
            'github_commit_sha' => $note->github_commit_sha,
            'data' => $service->serialize($note),
        ], $result['save_status'] === 'created' ? 201 : 200);
    }

    private function templateRules(bool $creating): array
    {
        return [
            'confirmed' => ['required', 'accepted'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'entries' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:100'],
            'entries.*.exercise_id' => ['required', 'integer', 'exists:exercises,id'],
            'entries.*.sets' => ['required', 'integer', 'min:1', 'max:100'],
            'entries.*.repetitions' => ['required', 'integer', 'min:1', 'max:1000'],
            'entries.*.weight' => ['required', 'numeric', 'min:0', 'max:2000'],
            'entries.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function templateData(array $data): array
    {
        $template = collect($data)->only(['title', 'description'])->all();

        if (array_key_exists('entries', $data)) {
            $template['payload'] = [
                'entries' => collect($data['entries'])->map(fn ($entry) => [
                    'exercise_id' => $entry['exercise_id'],
                    'sets' => $entry['sets'],
                    'reps' => $entry['repetitions'],
                    'weight' => $entry['weight'],
                    'notes' => $entry['notes'] ?? null,
                ])->all(),
            ];
        }

        return $template;
    }

    public function workoutHistory(Request $request, GymRalphIntegration $integration)
    {
        $data = $request->validate([
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'exercise_id' => ['nullable', 'integer', 'exists:exercises,id'],
            'training_phase' => ['nullable', 'string', 'max:100'],
            'programme_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $integration->workoutQuery($request->user())
            ->when($data['date'] ?? null, fn ($query, $date) => $query->whereDate('date', $date))
            ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
            ->when($data['exercise_id'] ?? null, fn ($query, $id) => $query->whereHas('entries', fn ($query) => $query->where('exercise_id', $id)))
            ->when($data['training_phase'] ?? null, fn ($query, $phase) => $query->where('training_phase', $phase))
            ->when($data['programme_id'] ?? null, fn ($query, $id) => $query->where('workout_template_id', $id))
            ->orderByDesc('date')->orderByDesc('id');

        $workouts = $query->limit($data['limit'] ?? 20)->get();

        return response()->json([
            'data' => $workouts->map(fn ($workout) => $integration->serializeWorkout($workout)),
            'count' => $workouts->count(),
        ]);
    }

    public function workout(Request $request, int $workout, GymRalphIntegration $integration)
    {
        return response()->json(['data' => $integration->serializeWorkout(
            $integration->workoutQuery($request->user())->findOrFail($workout)
        )]);
    }

    public function resolveExercises(Request $request, GymRalphIntegration $integration)
    {
        $data = $request->validate([
            'names' => ['nullable', 'array', 'min:1', 'max:50', 'required_without:exercise_ids'],
            'names.*' => ['required', 'string', 'max:100'],
            'exercise_ids' => ['nullable', 'array', 'min:1', 'max:50', 'required_without:names'],
            'exercise_ids.*' => ['required', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        return response()->json(['data' => $integration->resolveExercises(
            $request->user(),
            $data['names'] ?? [],
            $data['limit'] ?? 5,
            $data['exercise_ids'] ?? [],
        )]);
    }

    public function registerExerciseAlias(Request $request, GymRalphIntegration $integration)
    {
        $data = $request->validate([
            'alias' => ['required', 'string', 'min:2', 'max:100'],
            'exercise_id' => ['required', 'integer', 'exists:exercises,id'],
            'confirmed' => ['required', 'accepted'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $exercise = Exercise::query()
            ->whereKey($data['exercise_id'])
            ->whereRaw("LOWER(exercise_name) NOT LIKE '%deprecated%'")
            ->firstOrFail();
        $normalized = $integration->normalize($data['alias']);
        $alias = $request->user()->exerciseAliases()->updateOrCreate(
            ['normalized_alias' => $normalized],
            [
                'exercise_id' => $exercise->id,
                'alias' => $data['alias'],
                'source' => 'confirmed_by_athlete',
                'confirmed_at' => now(),
                'notes' => $data['notes'] ?? null,
            ],
        );

        return response()->json([
            'alias_id' => $alias->id,
            'save_status' => $alias->wasRecentlyCreated ? 'created' : 'updated',
            'data' => [
                'alias' => $alias->alias,
                'normalized_alias' => $alias->normalized_alias,
                'exercise' => $integration->serializeExercise($exercise->load('aliases')),
                'confirmed_at' => $alias->confirmed_at?->toISOString(),
            ],
        ], $alias->wasRecentlyCreated ? 201 : 200);
    }

    public function exerciseHistory(Request $request, Exercise $exercise, GymRalphIntegration $integration)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $workouts = $integration->workoutQuery($request->user())
            ->whereHas('entries', fn ($query) => $query->where('exercise_id', $exercise->id))
            ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
            ->orderByDesc('date')->limit($data['limit'] ?? 5)->get();

        return response()->json([
            'exercise' => $integration->serializeExercise($exercise->load('aliases')),
            'performances' => $workouts->map(function ($workout) use ($integration, $exercise) {
                $serialized = $integration->serializeWorkout($workout);
                $serialized['entries'] = collect($serialized['entries'])->where('exercise_id', $exercise->id)->values()->all();

                return $serialized;
            }),
        ]);
    }

    public function submitWorkout(Request $request, GymRalphIntegration $integration)
    {
        $data = $request->validate($this->workoutRules($request, true));
        $result = $integration->saveWorkout($request->user(), $data);

        return response()->json([
            'workout_id' => $result['workout']->id,
            'save_status' => $result['status'],
            'idempotency_key' => $data['idempotency_key'],
            'data' => $integration->serializeWorkout($result['workout']),
        ], $result['status'] === 'created' ? 201 : 200);
    }

    public function updateWorkout(Request $request, int $workout, GymRalphIntegration $integration)
    {
        $model = $integration->workoutQuery($request->user())->findOrFail($workout);
        $data = $request->validate($this->workoutRules($request, false));
        $result = $integration->saveWorkout($request->user(), $data, $model);

        return response()->json([
            'workout_id' => $model->id,
            'save_status' => 'updated',
            'data' => $integration->serializeWorkout($result['workout']),
        ]);
    }

    public function recordMeasurement(Request $request, UpsertJournalForDate $upsertJournalForDate)
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'measured_at' => ['required', 'date'],
            'type' => ['required', Rule::in(['bodyweight', 'waist'])],
            'value' => ['required', 'numeric', 'min:0', 'max:1000'],
            'unit' => ['required', Rule::in(['kg', 'lb', 'stone', 'cm', 'in'])],
            'source' => ['nullable', 'string', 'max:64'],
            'conditions' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($data['type'] === 'bodyweight') {
            if (! in_array($data['unit'], ['lb', 'kg', 'stone'], true)) {
                throw ValidationException::withMessages([
                    'unit' => 'Bodyweight must use lb, kg, or stone.',
                ]);
            }

            $weight = match ($data['unit']) {
                'kg' => (float) $data['value'] * 2.2046226218,
                'stone' => (float) $data['value'] * 14,
                default => (float) $data['value'],
            };
            $weight = round($weight, 2);
            $date = Carbon::parse($data['measured_at'])->toDateString();
            $existing = $request->user()->journals()->whereDate('date', $date)->first();
            $saveStatus = $existing === null || $existing->weight === null
                ? 'created'
                : (abs((float) $existing->weight - $weight) < 0.001 ? 'already_saved' : 'updated');
            $journal = $upsertJournalForDate->handle($request->user(), [
                'date' => $date,
                'weight' => $weight,
            ]);

            return response()->json([
                'measurement_id' => $journal->id,
                'save_status' => $saveStatus,
                'data' => [
                    'measurement_id' => $journal->id,
                    'measured_at' => $journal->date?->startOfDay()->toISOString(),
                    'type' => 'bodyweight',
                    'value' => (float) $journal->weight,
                    'unit' => 'lb',
                    'source' => 'nextrep_journal',
                    'conditions' => null,
                    'notes' => null,
                ],
            ], $saveStatus === 'created' ? 201 : 200);
        }

        $measurement = $request->user()->bodyMeasurements()->firstOrCreate(
            ['idempotency_key' => $data['idempotency_key']], $data
        );

        return response()->json([
            'measurement_id' => $measurement->id,
            'save_status' => $measurement->wasRecentlyCreated ? 'created' : 'already_saved',
            'data' => $measurement,
        ], $measurement->wasRecentlyCreated ? 201 : 200);
    }

    public function measurementHistory(Request $request)
    {
        $data = $request->validate([
            'type' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $limit = $data['limit'] ?? 100;
        $measurements = collect();

        if (! isset($data['type']) || $data['type'] === 'bodyweight') {
            $journalWeights = $request->user()->journals()
                ->whereNotNull('weight')
                ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
                ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
                ->latest('date')
                ->limit($limit)
                ->get()
                ->map(fn ($journal) => [
                    'measurement_id' => $journal->id,
                    'measured_at' => $journal->date?->startOfDay()->toISOString(),
                    'type' => 'bodyweight',
                    'value' => (float) $journal->weight,
                    'unit' => 'lb',
                    'source' => 'nextrep_journal',
                    'conditions' => null,
                    'notes' => null,
                ]);
            $measurements = $measurements->concat($journalWeights);
        }

        if (($data['type'] ?? null) !== 'bodyweight') {
            $storedMeasurements = $request->user()->bodyMeasurements()
                ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
                ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('measured_at', '>=', $date))
                ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('measured_at', '<=', $date))
                ->latest('measured_at')
                ->limit($limit)
                ->get()
                ->map(fn ($measurement) => [
                    'measurement_id' => $measurement->id,
                    'measured_at' => $measurement->measured_at?->toISOString(),
                    'type' => $measurement->type,
                    'value' => $measurement->value,
                    'unit' => $measurement->unit,
                    'source' => $measurement->source,
                    'conditions' => $measurement->conditions,
                    'notes' => $measurement->notes,
                ]);
            $measurements = $measurements->concat($storedMeasurements);
        }

        $measurements = $measurements
            ->sortByDesc('measured_at')
            ->take($limit)
            ->values();

        return response()->json([
            'data' => $measurements,
            'count' => $measurements->count(),
        ]);
    }

    public function recordActivity(Request $request, UpsertJournalForDate $upsertJournalForDate)
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'steps' => ['required', 'integer', 'min:0', 'max:200000'],
            'step_goal' => ['nullable', 'integer', 'min:0', 'max:200000'],
            'distance' => ['nullable', 'numeric', 'min:0'],
            'distance_unit' => ['nullable', Rule::in(['km', 'mi', 'm'])],
            'active_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'walking_duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'estimated_calories' => ['nullable', 'numeric', 'min:0'],
            'source' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $existing = $request->user()->journals()->whereDate('date', $data['date'])->first();
        $saveStatus = $existing === null || $existing->steps === null
            ? 'created'
            : ((int) $existing->steps === (int) $data['steps'] ? 'already_saved' : 'updated');
        $journal = $upsertJournalForDate->handle($request->user(), [
            'date' => $data['date'],
            'steps' => $data['steps'],
        ]);

        return response()->json([
            'activity_id' => $journal->id,
            'save_status' => $saveStatus,
            'data' => [
                'activity_id' => $journal->id,
                'date' => $journal->date?->toDateString(),
                'steps' => (int) $journal->steps,
                'step_goal' => null,
                'distance' => null,
                'distance_unit' => null,
                'active_minutes' => null,
                'walking_duration_seconds' => null,
                'estimated_calories' => null,
                'source' => 'nextrep_journal',
                'goal_completed' => false,
                'notes' => null,
            ],
        ], $saveStatus === 'created' ? 201 : 200);
    }

    public function activityHistory(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'source' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $activities = $request->user()->journals()
            ->whereNotNull('steps')
            ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
            ->latest('date')
            ->limit($data['limit'] ?? 100)
            ->get();

        if (isset($data['source']) && ! in_array($data['source'], ['journal', 'nextrep_journal'], true)) {
            $activities = collect();
        }

        return response()->json([
            'data' => $activities->map(fn ($journal) => [
                'activity_id' => $journal->id,
                'date' => $journal->date?->toDateString(),
                'steps' => (int) $journal->steps,
                'step_goal' => null,
                'distance' => null,
                'distance_unit' => null,
                'active_minutes' => null,
                'walking_duration_seconds' => null,
                'estimated_calories' => null,
                'source' => 'nextrep_journal',
                'goal_completed' => false,
                'notes' => null,
            ]),
            'count' => $activities->count(),
        ]);
    }

    private function workoutRules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => [$required, 'string', 'min:8', 'max:100'],
            'title' => [$required, 'string', 'min:3', 'max:255'],
            'date' => [$required, 'date'],
            'started_at' => ['nullable', 'date_format:H:i'],
            'finished_at' => ['nullable', 'date_format:H:i'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:172800'],
            'timezone' => ['nullable', 'timezone:all'],
            'training_phase' => ['nullable', 'string', 'max:100'],
            'workout_template_id' => [
                'nullable',
                'integer',
                Rule::exists('workout_templates', 'id')->where('user_id', $request->user()->id),
            ],
            'status' => ['nullable', Rule::in(['planned', 'in_progress', 'completed', 'void'])],
            'notes' => ['nullable', 'string', 'max:10000'],
            'recovery_observations' => ['nullable', 'string', 'max:5000'],
            'energy_level' => ['nullable', 'integer', 'min:1', 'max:10'],
            'difficulty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'source' => ['nullable', 'string', 'max:64'],
            'replace_entries' => ['nullable', 'boolean'],
            'delete_entry_ids' => ['nullable', 'array'],
            'delete_entry_ids.*' => ['integer', 'min:1'],
            'delete_set_ids' => ['nullable', 'array'],
            'delete_set_ids.*' => ['integer', 'min:1'],
            'entries' => [$required, 'array', 'min:1'],
            'entries.*.entry_id' => ['nullable', 'integer', 'min:1'],
            'entries.*.exercise_id' => ['required', 'integer', 'exists:exercises,id'],
            'entries.*.position' => ['nullable', 'integer', 'min:1'],
            'entries.*.notes' => ['nullable', 'string', 'max:5000'],
            'entries.*.sets' => ['required', 'array', 'min:1'],
            'entries.*.sets.*.set_id' => ['nullable', 'integer', 'min:1'],
            'entries.*.sets.*.set_number' => ['nullable', 'integer', 'min:1'],
            'entries.*.sets.*.weight' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'entries.*.sets.*.weight_unit' => ['nullable', Rule::in(['kg', 'lb', 'bodyweight'])],
            'entries.*.sets.*.weight_convention' => ['nullable', Rule::in(['per_hand', 'total_load', 'machine_setting', 'added_bodyweight', 'assistance'])],
            'entries.*.sets.*.repetitions' => ['nullable', 'integer', 'min:0', 'max:5000', 'required_without:entries.*.sets.*.duration_seconds'],
            'entries.*.sets.*.duration_seconds' => ['nullable', 'integer', 'min:1', 'max:86400', 'required_without:entries.*.sets.*.repetitions'],
            'entries.*.sets.*.distance' => ['nullable', 'numeric', 'min:0'],
            'entries.*.sets.*.distance_unit' => ['nullable', Rule::in(['m', 'km', 'mi'])],
            'entries.*.sets.*.side' => ['nullable', Rule::in(['left', 'right', 'bilateral'])],
            'entries.*.sets.*.set_type' => ['nullable', Rule::in(['warm_up', 'working', 'top_set', 'back_off', 'drop_set'])],
            'entries.*.sets.*.rpe' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'entries.*.sets.*.rir' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'entries.*.sets.*.rest_seconds' => ['nullable', 'integer', 'min:0', 'max:7200'],
            'entries.*.sets.*.tempo' => ['nullable', 'string', 'max:32'],
            'entries.*.sets.*.failed_repetitions' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'entries.*.sets.*.partial_repetitions' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'entries.*.sets.*.termination_reason' => ['nullable', 'string', 'max:255'],
            'entries.*.sets.*.range_of_motion_notes' => ['nullable', 'string', 'max:2000'],
            'entries.*.sets.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
