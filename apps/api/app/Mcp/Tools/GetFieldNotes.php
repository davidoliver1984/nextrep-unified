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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_field_notes')]
#[Description('Returns structured Gym Ralph product field notes stored by NextRep and their canonical GitHub synchronisation status.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetFieldNotes extends Tool
{
    use AuthorizesMcpScopes;

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->format('date')->nullable(),
            'from' => $schema->string()->format('date')->nullable(),
            'to' => $schema->string()->format('date')->nullable(),
            'category' => $schema->string()->max(100)->nullable(),
            'status' => $schema->string()->enum(['open', 'accepted', 'implemented', 'rejected'])->nullable(),
            'limit' => $schema->integer()->min(1)->max(100)->nullable(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'count' => $schema->integer()->required(),
            'notes' => $schema->array()->required()->items($schema->object()),
            'journal_status' => $schema->string()->enum(['available', 'unavailable'])->required(),
            'journal_markdown' => $schema->string()->nullable(),
            'github_file_sha' => $schema->string()->nullable(),
        ];
    }

    public function handle(Request $request, FieldNoteService $service): Response|ResponseFactory
    {
        if (! $this->canUseScope($request, 'mcp:read')) {
            return Response::error('This token does not have the mcp:read scope.');
        }

        $data = $request->validate([
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:open,accepted,implemented,rejected'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $notes = $service->query($request->user())
            ->when($data['date'] ?? null, fn ($query, $date) => $query->whereDate('date', $date))
            ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('date', '>=', $date))
            ->when($data['to'] ?? null, fn ($query, $date) => $query->whereDate('date', '<=', $date))
            ->when($data['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('date')->latest('id')->limit($data['limit'] ?? 50)->get();

        $journal = $service->canonicalJournal();

        return Response::structured([
            'count' => $notes->count(),
            'notes' => $notes->map(fn ($note) => $service->serialize($note))->all(),
            'journal_status' => $journal['status'],
            'journal_markdown' => $journal['markdown'],
            'github_file_sha' => $journal['file_sha'],
        ]);
    }
}
