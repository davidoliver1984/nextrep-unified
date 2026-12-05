<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserExerciseAlias extends Model
{
    protected $fillable = [
        'exercise_id',
        'alias',
        'normalized_alias',
        'source',
        'confirmed_at',
        'notes',
    ];

    protected $casts = ['confirmed_at' => 'datetime'];

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
