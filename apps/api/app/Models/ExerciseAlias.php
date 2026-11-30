<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExerciseAlias extends Model
{
    protected $fillable = ['alias', 'normalized_alias'];

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }
}
