<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Services\GymRalphIntegration;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GymRalphController extends Controller
{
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
            'names' => ['required', 'array', 'min:1', 'max:50'],
            'names.*' => ['required', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        return response()->json(['data' => $integration->resolveExercises(
            $request->user(), $data['names'], $data['limit'] ?? 5
        )]);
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

    public function recordMeasurement(Request $request)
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
        $measurement = $request->user()->bodyMeasurements()->firstOrCreate(
            ['idempotency_key' => $data['idempotency_key']], $data
        );

        return response()->json([
            'measurement_id' => $measurement->id,
            'save_status' => $measurement->wasRecentlyCreated ? 'created' : 'already_saved',
            'data' => $measurement,
        ], $measurement->wasRecentlyCreated ? 201 : 200);
    }

    public function recordActivity(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'steps' => ['nullable', 'integer', 'min:0', 'max:200000'],
            'step_goal' => ['nullable', 'integer', 'min:0', 'max:200000'],
            'distance' => ['nullable', 'numeric', 'min:0'],
            'distance_unit' => ['nullable', Rule::in(['km', 'mi', 'm'])],
            'active_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'walking_duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'estimated_calories' => ['nullable', 'numeric', 'min:0'],
            'source' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $source = $data['source'] ?? 'gym_ralph';
        $activity = $request->user()->dailyActivities()
            ->whereDate('date', $data['date'])
            ->where('source', $source)
            ->first();
        if ($activity === null) {
            $activity = $request->user()->dailyActivities()->create([...$data, 'source' => $source]);
        } else {
            $activity->update([...$data, 'source' => $source]);
        }

        return response()->json([
            'activity_id' => $activity->id,
            'save_status' => $activity->wasRecentlyCreated ? 'created' : 'updated',
            'data' => $activity,
        ], $activity->wasRecentlyCreated ? 201 : 200);
    }

    private function workoutRules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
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
