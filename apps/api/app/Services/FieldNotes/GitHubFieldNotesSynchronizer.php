<?php

namespace App\Services\FieldNotes;

use App\Models\FieldNote;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GitHubFieldNotesSynchronizer
{
    private const MAX_ATTEMPTS = 4;

    public function sync(FieldNote $note): array
    {
        $token = config('services.gym_ralph_field_notes.token');
        if (blank($token)) {
            throw new RuntimeException('GitHub field-notes synchronisation is not configured.');
        }

        $endpoint = $this->contentsEndpoint();
        $branch = config('services.gym_ralph_field_notes.branch');

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $current = $this->github($token)->get($endpoint, ['ref' => $branch]);
            $current->throw();

            $encoded = str_replace("\n", '', (string) $current->json('content'));
            $markdown = base64_decode($encoded, true);
            if ($markdown === false) {
                throw new RuntimeException('GitHub returned invalid field-notes content.');
            }

            $marker = $this->marker($note);
            if (str_contains($markdown, $marker)) {
                return [
                    'commit_sha' => $note->github_commit_sha,
                    'already_present' => true,
                ];
            }

            $updated = rtrim($markdown)."\n\n".$this->format($note)."\n";
            $response = $this->github($token)->put($endpoint, [
                'message' => "docs: append Gym Ralph field note {$note->public_id}",
                'content' => base64_encode($updated),
                'sha' => $current->json('sha'),
                'branch' => $branch,
            ]);

            if ($response->successful()) {
                return [
                    'commit_sha' => $response->json('commit.sha'),
                    'already_present' => false,
                ];
            }

            if ($response->status() !== 409 || $attempt === self::MAX_ATTEMPTS) {
                $response->throw();
            }
        }

        throw new RuntimeException('GitHub field-notes synchronisation did not complete.');
    }

    public function read(): array
    {
        $token = config('services.gym_ralph_field_notes.token');
        if (blank($token)) {
            throw new RuntimeException('GitHub field-notes synchronisation is not configured.');
        }

        $response = $this->github($token)->get($this->contentsEndpoint(), [
            'ref' => config('services.gym_ralph_field_notes.branch'),
        ]);
        $response->throw();
        $markdown = base64_decode(str_replace("\n", '', (string) $response->json('content')), true);
        if ($markdown === false) {
            throw new RuntimeException('GitHub returned invalid field-notes content.');
        }

        return ['markdown' => $markdown, 'file_sha' => $response->json('sha')];
    }

    public function format(FieldNote $note): string
    {
        $status = ucfirst(strtolower($note->status));
        $title = preg_replace('/\s+/', ' ', trim($note->title));

        return implode("\n", [
            $this->marker($note),
            "### {$note->date->toDateString()} — {$title}",
            '',
            "- **Note ID:** `{$note->public_id}`",
            '- **Category:** '.$this->field($note->category),
            '- **Observed:** '.$this->field($note->observed_behaviour),
            '- **Expected:** '.$this->field($note->expected_behaviour),
            '- **Impact:** '.$this->field($note->impact),
            '- **Evidence/IDs:** '.$this->field($note->evidence_and_record_ids),
            '- **V2 candidate:** '.$this->field($note->proposed_v2_improvement),
            '- **Acceptance test:** '.$this->field($note->acceptance_criteria),
            "- **Status:** {$status}",
            '- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.',
        ]);
    }

    private function github(string $token): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')
            ->withToken($token)
            ->acceptJson()
            ->withHeaders([
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'NextRep-Gym-Ralph',
            ])
            ->timeout(15);
    }

    private function contentsEndpoint(): string
    {
        $repository = config('services.gym_ralph_field_notes.repository');
        $path = collect(explode('/', config('services.gym_ralph_field_notes.path')))
            ->map(fn (string $segment) => rawurlencode($segment))
            ->implode('/');

        return "/repos/{$repository}/contents/{$path}";
    }

    private function marker(FieldNote $note): string
    {
        return "<!-- nextrep-gym-ralph-field-note:{$note->public_id} -->";
    }

    private function field(?string $value): string
    {
        return preg_replace('/\R/u', "\n  ", trim((string) $value));
    }
}
