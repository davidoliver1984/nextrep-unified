<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\AuthorizesMcpScopes;
use App\Queries\WorkoutTemplates\ListWorkoutTemplatesForUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_current_training_programme')]
#[Description('Returns the authenticated athlete\'s current NextRep workout templates, including canonical exercise IDs and prescribed sets, reps, weights, and notes.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetCurrentTrainingProgramme extends Tool
{
    use AuthorizesMcpScopes;

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['ok'])->required(),
            'programmes' => $schema->array()->required()->items(
                $schema->object([
                    'programme_id' => $schema->integer()->required(),
                    'title' => $schema->string()->required(),
                    'description' => $schema->string()->nullable(),
                    'exercises' => $schema->array()->required()->items(
                        $schema->object([
                            'entry_id' => $schema->integer()->required(),
                            'exercise_id' => $schema->integer()->required(),
                            'exercise_name' => $schema->string()->nullable(),
                            'sets' => $schema->integer()->required(),
                            'repetitions' => $schema->integer()->required(),
                            'weight' => $schema->number()->required(),
                            'notes' => $schema->string()->nullable(),
                        ])->withoutAdditionalProperties(),
                    ),
                ])->withoutAdditionalProperties(),
            ),
        ];
    }

    public function handle(Request $request, ListWorkoutTemplatesForUser $query): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:read')) {
            return Response::error('This token does not have the mcp:read scope.');
        }

        $templates = $query->handle($request->user())
            ->load('entries.exercise')
            ->map(fn ($template) => [
                'programme_id' => (int) $template->id,
                'title' => $template->title,
                'description' => $template->description,
                'exercises' => $template->entries->map(fn ($entry) => [
                    'entry_id' => (int) $entry->id,
                    'exercise_id' => (int) $entry->exercise_id,
                    'exercise_name' => $entry->exercise?->exercise_name,
                    'sets' => (int) $entry->sets,
                    'repetitions' => (int) $entry->reps,
                    'weight' => (float) $entry->weight,
                    'notes' => $entry->notes,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'status' => 'ok',
            'programmes' => $templates,
        ]);
    }
}
