<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\AuthorizesMcpScopes;
use App\Services\FieldNotes\FieldNoteService;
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

#[Name('append_field_note')]
#[Description('Idempotently appends one structured product observation to the designated Gym Ralph V2 field-notes journal. It cannot access any other repository path.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class AppendFieldNote extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->format('date')->required(),
            'title' => $schema->string()->min(3)->max(255)->required(),
            'category' => $schema->string()->min(2)->max(100)->required(),
            'observed_behaviour' => $schema->string()->max(20000)->required(),
            'expected_behaviour' => $schema->string()->max(20000)->required(),
            'impact' => $schema->string()->max(20000)->required(),
            'evidence_and_record_ids' => $schema->string()->max(20000)->required(),
            'proposed_v2_improvement' => $schema->string()->max(20000)->required(),
            'acceptance_criteria' => $schema->string()->max(20000)->required(),
            'status' => $schema->string()->enum(['open', 'accepted', 'implemented', 'rejected'])->required(),
            'idempotency_key' => $schema->string()->min(8)->max(100)->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'note_id' => $schema->string()->required(),
            'save_status' => $schema->string()->enum(['created', 'already_saved'])->required(),
            'sync_status' => $schema->string()->enum(['pending', 'synced'])->required(),
            'github_commit_sha' => $schema->string()->nullable(),
        ];
    }

    public function handle(Request $request, FieldNoteService $service): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:write')) {
            return Response::error('This token does not have the mcp:write scope.');
        }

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
            'status' => ['required', 'in:open,accepted,implemented,rejected'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
        ]);
        $result = $service->append($request->user(), $data);
        $note = $result['note'];

        return Response::structured([
            'note_id' => $note->public_id,
            'save_status' => $result['save_status'],
            'sync_status' => $note->sync_status,
            'github_commit_sha' => $note->github_commit_sha,
        ]);
    }
}
