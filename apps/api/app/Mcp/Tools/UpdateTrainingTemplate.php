<?php

namespace App\Mcp\Tools;

use App\Actions\WorkoutTemplates\UpdateWorkoutTemplate;
use App\Mcp\Support\AuthorizesMcpScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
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

#[Name('update_training_template')]
#[Description('Amends an athlete-owned NextRep training template. Supplying entries replaces the complete exercise prescription.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateTrainingTemplate extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'template_id' => $schema->integer()->min(1)->required(),
            'confirmed' => $schema->boolean()->required()->description('Must be true only after explicit athlete confirmation.'),
            'title' => $schema->string()->min(3)->max(255),
            'description' => $schema->string()->max(2000)->nullable(),
            'entries' => $schema->array()->min(1)->max(100)->items(
                $schema->object([
                    'exercise_id' => $schema->integer()->min(1)->required()->description('Canonical NextRep exercise identifier.'),
                    'sets' => $schema->integer()->min(1)->max(100)->required(),
                    'repetitions' => $schema->integer()->min(1)->max(1000)->required(),
                    'weight' => $schema->number()->min(0)->max(2000)->required(),
                    'notes' => $schema->string()->max(2000)->nullable(),
                ])->withoutAdditionalProperties(),
            ),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'template_id' => $schema->integer()->required(),
            'save_status' => $schema->string()->enum(['updated'])->required(),
        ];
    }

    public function handle(Request $request, UpdateWorkoutTemplate $action): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:write')) {
            return Response::error('This token does not have the mcp:write scope.');
        }

        $data = $request->validate([
            'template_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
            'title' => ['sometimes', 'string', 'min:3', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'entries' => ['sometimes', 'array', 'min:1', 'max:100'],
            'entries.*.exercise_id' => ['required', 'integer', 'exists:exercises,id'],
            'entries.*.sets' => ['required', 'integer', 'min:1', 'max:100'],
            'entries.*.repetitions' => ['required', 'integer', 'min:1', 'max:1000'],
            'entries.*.weight' => ['required', 'numeric', 'min:0', 'max:2000'],
            'entries.*.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! collect(['title', 'description', 'entries'])->contains(fn ($key) => array_key_exists($key, $data))) {
            throw ValidationException::withMessages(['template' => 'At least one template field must be supplied for amendment.']);
        }

        $template = $request->user()->workoutTemplates()->findOrFail($data['template_id']);
        $attributes = collect($data)->only(['title', 'description'])->all();
        if (array_key_exists('entries', $data)) {
            $attributes['payload'] = ['entries' => collect($data['entries'])->map(fn ($entry) => [
                'exercise_id' => $entry['exercise_id'],
                'sets' => $entry['sets'],
                'reps' => $entry['repetitions'],
                'weight' => $entry['weight'],
                'notes' => $entry['notes'] ?? null,
            ])->all()];
        }
        $action->handle($template, $attributes);

        return Response::structured([
            'template_id' => (int) $template->id,
            'save_status' => 'updated',
        ]);
    }
}
