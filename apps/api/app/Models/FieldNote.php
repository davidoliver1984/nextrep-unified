<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FieldNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'public_id',
        'date',
        'title',
        'category',
        'observed_behaviour',
        'expected_behaviour',
        'impact',
        'evidence_and_record_ids',
        'proposed_v2_improvement',
        'acceptance_criteria',
        'status',
        'idempotency_key',
        'source',
        'sync_status',
        'github_commit_sha',
        'synced_at',
        'sync_error',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'date' => 'date',
        'synced_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
