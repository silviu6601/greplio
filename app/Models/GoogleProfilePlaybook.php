<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Step 28A — one immutable Google Profile Optimization Playbook snapshot.
 */
class GoogleProfilePlaybook extends Model
{
    protected $fillable = [
        'version',
        'hash',
        'refreshed_at',
        'frozen_at',
        'source_status',
        'official_sources',
        'sections',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'refreshed_at' => 'datetime',
            'frozen_at' => 'datetime',
            'official_sources' => 'array',
            'sections' => 'array',
            'payload' => 'array',
        ];
    }
}
