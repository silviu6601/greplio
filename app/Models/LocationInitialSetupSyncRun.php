<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationInitialSetupSyncRun extends Model
{
    protected $fillable = [
        'tenant_id', 'location_id', 'trigger_source', 'status', 'dry_run',
        'dispatched_count', 'skipped_count', 'duplicate_skipped_count',
        'blocking_issues', 'dispatched_steps', 'skipped_steps',
        'duplicate_skipped_steps', 'warnings', 'error_message',
    ];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'dispatched_count' => 'integer',
            'skipped_count' => 'integer',
            'duplicate_skipped_count' => 'integer',
            'blocking_issues' => 'array',
            'dispatched_steps' => 'array',
            'skipped_steps' => 'array',
            'duplicate_skipped_steps' => 'array',
            'warnings' => 'array',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
