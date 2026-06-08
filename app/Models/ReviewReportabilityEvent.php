<?php

namespace App\Models;

use Database\Factories\ReviewReportabilityEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewReportabilityEvent extends Model
{
    /** @use HasFactory<ReviewReportabilityEventFactory> */
    use HasFactory;

    protected $fillable = [
        'review_reportability_analysis_id',
        'tenant_id',
        'location_id',
        'review_id',
        'user_id',
        'event_type',
        'from_status',
        'to_status',
        'message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewReportabilityEvent $event) {
            if ($event->review_reportability_analysis_id !== null) {
                $analysis = ReviewReportabilityAnalysis::query()->find($event->review_reportability_analysis_id);

                if ($analysis !== null) {
                    $event->tenant_id = $analysis->tenant_id;
                    $event->location_id = $analysis->location_id;
                    $event->review_id = $analysis->review_id;
                }
            }
        });
    }

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(ReviewReportabilityAnalysis::class, 'review_reportability_analysis_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
