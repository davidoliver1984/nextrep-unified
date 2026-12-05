<?php

namespace App\Actions\WorkoutTemplates;

use App\Models\WorkoutTemplate;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateWorkoutTemplate
{
    public function handle(WorkoutTemplate $template, array $data): WorkoutTemplate
    {
        return DB::transaction(function () use ($template, $data) {
            $template->update(Arr::only($data, ['title', 'description', 'payload']));

            if (isset($data['payload']) && array_key_exists('entries', $data['payload'])) {
                $template->entries()->delete();

                foreach ($data['payload']['entries'] as $entry) {
                    $template->entries()->create($entry);
                }
            }

            return $template->fresh()->load('entries.exercise');
        });
    }
}
