<?php

namespace App\Models;

use Database\Factories\CustomerRecoveryPlaybookFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Step 26A — one version of the Customer Recovery & Review Policy Playbook.
 *
 * Only the structured guidance stored here is ever given to the runtime
 * engine; raw research content is digested and discarded.
 */
class CustomerRecoveryPlaybook extends Model
{
    /** @use HasFactory<CustomerRecoveryPlaybookFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUPERSEDED = 'superseded';

    protected $fillable = [
        'version',
        'status',
        'refreshed_at',
        'guidance',
        'sources',
        'source_digest',
        'research_provider',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'guidance' => 'array',
            'sources' => 'array',
            'refreshed_at' => 'datetime',
        ];
    }
}
