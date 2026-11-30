<?php

namespace App\Mcp\Tools;

use App\Actions\Workouts\CreateWorkout;
use App\Http\Requests\StoreWorkoutRequest;
use App\Mcp\Support\AuthorizesMcpScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('submit_workout_session')]
#[Description('Saves a completed workout to NextRep. Use exercise IDs returned by NextRep and reuse the same idempotency key when retrying the same session.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[IsIdempotent]
class SubmitWorkoutSession extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'idempotency_key' => $schema->string()
                ->min(8)->max(100)->required()
                ->description('A stable unique key for this completed session, reused unchanged for retries.'),
            'title' => $schema->string()->min(5)->max(255)->required(),
            'date' => $schema->string()->format('date')->required(),
            'entries' => $schema->array()->min(1)->required()->items(
                $schema->object([
                    'exercise_id' => $schema->integer()->min(1)->required()
                        ->description('Canonical NextRep exercise identifier.'),
                    'sets' => $schema->integer()->min(1)->max(100)->required(),
                    'reps' => $schema->integer()->min(1)->max(1000)->required(),
                    'weight' => $schema->number()->min(0)->max(2000)->required(),
                    'notes' => $schema->string()->max(2000)->nullable(),
                ])->withoutAdditionalProperties(),
            ),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'workout_id' => $schema->integer()->required(),
            'save_status' => $schema->string()
                ->enum(['created', 'already_saved'])->required(),
            'idempotency_key' => $schema->string()->required(),
        ];
    }

    public function handle(Request $request, CreateWorkout $action): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:write')) {
            return Response::error('This token does not have the mcp:write scope.');
        }

        $key = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
        ])['idempotency_key'];

        $existing = $request->user()->workouts()
            ->where('idempotency_key', $key)
            ->first();

        if ($existing !== null) {
            return $this->savedResponse($existing->id, $key, 'already_saved');
        }

        $rules = (new StoreWorkoutRequest)->rules();
        $rules['idempotency_key'][0] = 'required';

        try {
            $workout = $action->handle(
                $request->user(),
                $request->validate($rules),
            );
        } catch (QueryException $exception) {
            $workout = $request->user()->workouts()
                ->where('idempotency_key', $key)
                ->first();

            if ($workout === null) {
                throw $exception;
            }
        }

        return $this->savedResponse(
            $workout->id,
            $key,
            $workout->wasRecentlyCreated ? 'created' : 'already_saved',
        );
    }

    private function savedResponse(int $workoutId, string $key, string $saveStatus): ResponseFactory
    {
        return Response::structured([
            'workout_id' => $workoutId,
            'save_status' => $saveStatus,
            'idempotency_key' => $key,
        ]);
    }
}
