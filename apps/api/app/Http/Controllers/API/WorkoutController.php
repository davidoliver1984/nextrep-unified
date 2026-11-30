<?php

namespace App\Http\Controllers\API;

use App\Actions\Workouts\CreateWorkout;
use App\Actions\Workouts\DeleteWorkout;
use App\Actions\Workouts\UpdateWorkout;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListWorkoutsRequest;
use App\Http\Requests\StoreWorkoutRequest;
use App\Http\Requests\UpdateWorkoutRequest;
use App\Http\Resources\WorkoutResource;
use App\Models\Workout;
use App\Queries\Workouts\ListWorkoutsForUser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class WorkoutController extends Controller
{
    use AuthorizesRequests;

    public function __construct()
    {
        $this->authorizeResource(Workout::class, 'workout');
    }

    public function index(ListWorkoutsRequest $request, ListWorkoutsForUser $query)
    {
        $workouts = $query->handle(
            $request->user(),
            $request->integer('journal_id') ?: null,
            $request->integer('per_page', 10),
        );

        return WorkoutResource::collection($workouts);
    }

    public function store(StoreWorkoutRequest $request, CreateWorkout $action)
    {
        $data = $request->validated();

        try {
            $workout = $action->handle($request->user(), $data);
        } catch (QueryException $exception) {
            $workout = isset($data['idempotency_key'])
                ? $request->user()->workouts()
                    ->where('idempotency_key', $data['idempotency_key'])
                    ->first()
                : null;

            if ($workout === null) {
                throw $exception;
            }
        }

        $saveStatus = $workout->wasRecentlyCreated ? 'created' : 'already_saved';

        return (new WorkoutResource($workout))
            ->response()
            ->setStatusCode($workout->wasRecentlyCreated ? 201 : 200)
            ->setData([
                'data' => (new WorkoutResource($workout))->resolve($request),
                'save_status' => $saveStatus,
            ]);
    }

    public function show(Workout $workout)
    {
        return new WorkoutResource(
            $workout->load(['journal:id,date', 'entries.exercise'])
        );
    }

    public function update(UpdateWorkoutRequest $request, Workout $workout, UpdateWorkout $action)
    {
        return new WorkoutResource(
            $action->handle($workout, $request->validated())
        );
    }

    public function destroy(Workout $workout, DeleteWorkout $action)
    {
        $action->handle($workout);

        return response()->noContent();
    }
}
