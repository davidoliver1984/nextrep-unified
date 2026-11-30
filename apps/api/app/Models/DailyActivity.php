<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyActivity extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected $casts = [
        'date' => 'date',
        'distance' => 'float',
        'estimated_calories' => 'float',
    ];
}
