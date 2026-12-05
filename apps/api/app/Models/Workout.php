<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Workout extends Model
{
    use HasFactory;

    protected $fillable = [
        'journal_id',
        'workout_template_id',
        'title',
        'date',
        'idempotency_key',
        'started_at',
        'finished_at',
        'duration_seconds',
        'timezone',
        'training_phase',
        'status',
        'notes',
        'recovery_observations',
        'energy_level',
        'difficulty',
        'source',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'journal_id' => 'integer',
        'title' => 'string',
        'date' => 'date',
        'idempotency_key' => 'string',
    ];

    public function entries()
    {
        return $this->hasMany(WorkoutEntry::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function journal()
    {
        return $this->belongsTo(Journal::class);
    }

    public function template()
    {
        return $this->belongsTo(WorkoutTemplate::class, 'workout_template_id');
    }
}
