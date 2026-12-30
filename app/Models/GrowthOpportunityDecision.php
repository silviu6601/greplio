<?php

namespace App\Models;

use App\Jobs\ExpandDeclinedService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GrowthOpportunityDecision extends Model
{
    public const YES = 'yes';

    public const YES_247 = 'yes_247';

    public const YES_BUSINESS_HOURS = 'yes_business_hours';

    public const NO = 'no';

    public const UNSURE = 'unsure';

    public const ASK_LATER = 'ask_later';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'team_id',
        'scope_key',
        'business_key',
        'subject_type',
        'subject_key',
        'decision',
        'availability',
        'note',
        'decided_at',
        'follow_up_after',
        'corrected_at',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'follow_up_after' => 'datetime',
            'corrected_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    protected static function booted(): void
    {
        // A "no" also covers other wording for the service; that is asked for once, in the background.
        static::saved(function (self $decision): void {
            if ($decision->subject_type === 'service' && $decision->declinesService() && ($decision->wasRecentlyCreated || $decision->wasChanged('decision'))) {
                ExpandDeclinedService::dispatch($decision->id)->afterCommit();
            }
        });
    }

    public function confirmsService(): bool
    {
        return in_array($this->decision, [self::YES, self::YES_247, self::YES_BUSINESS_HOURS], true);
    }

    public function declinesService(): bool
    {
        return $this->decision === self::NO;
    }

    public function isDeferred(): bool
    {
        return $this->decision === self::ASK_LATER;
    }
}
