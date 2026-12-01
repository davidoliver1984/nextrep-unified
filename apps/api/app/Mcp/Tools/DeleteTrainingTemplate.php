<?php

namespace App\Mcp\Tools;

use App\Actions\WorkoutTemplates\DeleteWorkoutTemplate;
use App\Mcp\Support\AuthorizesMcpScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('delete_training_template')]
#[Description('Deletes an athlete-owned NextRep training template after explicit confirmation. Repeating the same deletion is safe.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class DeleteTrainingTemplate extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'template_id' => $schema->integer()->min(1)->required(),
            'confirmed' => $schema->boolean()->required()->description('Must be true only after explicit athlete confirmation.'),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'template_id' => $schema->integer()->required(),
            'save_status' => $schema->string()->enum(['deleted', 'already_deleted'])->required(),
        ];
    }

    public function handle(Request $request, DeleteWorkoutTemplate $action): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:write')) {
            return Response::error('This token does not have the mcp:write scope.');
        }

        $data = $request->validate([
            'template_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $template = $request->user()->workoutTemplates()->find($data['template_id']);

        if ($template === null) {
            return Response::structured([
                'template_id' => $data['template_id'],
                'save_status' => 'already_deleted',
            ]);
        }

        $action->handle($template);

        return Response::structured([
            'template_id' => $data['template_id'],
            'save_status' => 'deleted',
        ]);
    }
}
