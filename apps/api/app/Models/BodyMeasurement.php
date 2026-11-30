<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BodyMeasurement extends Model
{
    protected $guarded = ['id', 'user_id'];

    protected $casts = ['measured_at' => 'datetime', 'value' => 'float'];
}
