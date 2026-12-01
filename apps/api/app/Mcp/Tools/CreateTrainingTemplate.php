<?php

namespace App\Mcp\Tools;

use App\Actions\WorkoutTemplates\CreateWorkoutTemplate;
use App\Mcp\Support\AuthorizesMcpScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_training_template')]
#[Description('Creates a NextRep training template from canonical exercise IDs after the athlete explicitly confirms the exact prescription.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateTrainingTemplate extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'confirmed' => $schema->boolean()->required()->description('Must be true only after explicit athlete confirmation.'),
            'title' => $schema->string()->min(3)->max(255)->required(),
            'description' => $schema->string()->max(2000)->nullable(),
            'entries' => $this->entriesSchema($schema)->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'template_id' => $schema->integer()->required(),
            'save_status' => $schema->string()->enum(['created'])->required(),
        ];
    }

    public function handle(Request $request, CreateWorkoutTemplate $action): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:write')) {
            return Response::error('This token does not have the mcp:write scope.');
        }

        $data = $request->validate($this->rules(true));
        $template = $action->handle($request->user(), $this->actionData($data));

        return Response::structured([
            'template_id' => (int) $template->id,
            'save_status' => 'created',
        ]);
    }

    private function entriesSchema(JsonSchema $schema)
    {
        return $schema->array()->min(1)->max(100)->items(
            $schema->object([
                'exercise_id' => $schema->integer()->min(1)->required()->description('Canonical NextRep exercise identifier.'),
                'sets' => $schema->integer()->min(1)->max(100)->required(),
                'repetitions' => $schema->integer()->min(1)->max(1000)->required(),
                'weight' => $schema->number()->min(0)->max(2000)->required(),
                'notes' => $schema->string()->max(2000)->nullable(),
            ])->withoutAdditionalProperties(),
        );
    }

    private function rules(bool $creating): array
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

    private function actionData(array $data): array
    {
        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'payload' => ['entries' => collect($data['entries'])->map(fn ($entry) => [
                'exercise_id' => $entry['exercise_id'],
                'sets' => $entry['sets'],
                'reps' => $entry['repetitions'],
                'weight' => $entry['weight'],
                'notes' => $entry['notes'] ?? null,
            ])->all()],
        ];
    }
}
