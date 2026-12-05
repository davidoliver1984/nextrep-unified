<?php

namespace App\Actions\WorkoutSets;

use Illuminate\Support\Facades\DB;

class BackfillLegacyWorkoutSets
{
    public function handle(): int
    {
        $created = 0;

        DB::table('workout_entries')
            ->select(['id', 'sets', 'reps', 'weight', 'created_at', 'updated_at'])
            ->whereNotNull('workout_id')
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('workout_sets')
                ->whereColumn('workout_sets.workout_entry_id', 'workout_entries.id'))
            ->orderBy('id')
            ->chunkById(500, function ($entries) use (&$created) {
                $rows = [];

                foreach ($entries as $entry) {
                    for ($setNumber = 1; $setNumber <= max(1, (int) $entry->sets); $setNumber++) {
                        $rows[] = [
                            'workout_entry_id' => $entry->id,
                            'set_number' => $setNumber,
                            'weight' => $entry->weight,
                            'weight_unit' => 'kg',
                            'repetitions' => (int) $entry->reps,
                            'set_type' => 'working',
                            'failed_repetitions' => 0,
                            'partial_repetitions' => 0,
                            'legacy_grouped' => true,
                            'created_at' => $entry->created_at ?? now(),
                            'updated_at' => $entry->updated_at ?? now(),
                        ];
                    }
                }

                if ($rows !== []) {
                    DB::table('workout_sets')->insert($rows);
                    $created += count($rows);
                }
            }, 'id');

        return $created;
    }
}
