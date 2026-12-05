<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkoutSet extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'weight' => 'float',
        'distance' => 'float',
        'rpe' => 'float',
        'rir' => 'float',
    ];

    public function entry()
    {
        return $this->belongsTo(WorkoutEntry::class, 'workout_entry_id');
    }
}
