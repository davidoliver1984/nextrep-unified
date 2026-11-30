<?php

namespace App\Services\FieldNotes;

use App\Models\FieldNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

class FieldNoteService
{
    public function __construct(private readonly GitHubFieldNotesSynchronizer $synchronizer)
    {
    }

    public function append(User $user, array $data): array
    {
        $note = $user->fieldNotes()->firstOrCreate(
            ['idempotency_key' => $data['idempotency_key']],
            [
                ...$data,
                'public_id' => (string) Str::uuid(),
                'source' => 'gym_ralph',
                'sync_status' => 'pending',
            ],
        );
        $saveStatus = $note->wasRecentlyCreated ? 'created' : 'already_saved';

        if ($note->sync_status !== 'synced') {
            try {
                $result = $this->synchronizer->sync($note);
                $note->update([
                    'sync_status' => 'synced',
                    'github_commit_sha' => $result['commit_sha'] ?? $note->github_commit_sha,
                    'synced_at' => now(),
                    'sync_error' => null,
                ]);
            } catch (Throwable $exception) {
                report($exception);
                $note->update([
                    'sync_status' => 'pending',
                    'sync_error' => Str::limit($exception->getMessage(), 1900),
                ]);
            }
        }

        return [
            'note' => $note->refresh(),
            'save_status' => $saveStatus,
        ];
    }

    public function query(User $user): Builder
    {
        return $user->fieldNotes()->getQuery();
    }

    public function canonicalJournal(): array
    {
        try {
            return ['status' => 'available', ...$this->synchronizer->read()];
        } catch (Throwable $exception) {
            report($exception);

            return ['status' => 'unavailable', 'markdown' => null, 'file_sha' => null];
        }
    }

    public function serialize(FieldNote $note): array
    {
        return [
            'note_id' => $note->public_id,
            'date' => $note->date?->toDateString(),
            'title' => $note->title,
            'category' => $note->category,
            'observed_behaviour' => $note->observed_behaviour,
            'expected_behaviour' => $note->expected_behaviour,
            'impact' => $note->impact,
            'evidence_and_record_ids' => $note->evidence_and_record_ids,
            'proposed_v2_improvement' => $note->proposed_v2_improvement,
            'acceptance_criteria' => $note->acceptance_criteria,
            'status' => $note->status,
            'source' => $note->source,
            'sync_status' => $note->sync_status,
            'github_commit_sha' => $note->github_commit_sha,
            'synced_at' => $note->synced_at?->toISOString(),
            'created_at' => $note->created_at?->toISOString(),
        ];
    }
}
