<?php

namespace App\Models;

use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestTemplateStatus;
use Database\Factories\ReviewRequestTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewRequestTemplate extends Model
{
    /** @use HasFactory<ReviewRequestTemplateFactory> */
    use HasFactory;

    public const SAFE_DEFAULT_BODY = 'Thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}}.';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'name',
        'channel',
        'subject',
        'body',
        'status',
        'is_default',
        'compliance_notes',
        'metadata',
    ];

    protected $attributes = [
        'channel' => ReviewRequestChannel::EMAIL,
        'status' => ReviewRequestTemplateStatus::ACTIVE,
        'is_default' => false,
        'body' => self::SAFE_DEFAULT_BODY,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestTemplate $template): void {
            if ($template->location_id !== null) {
                $location = Location::query()->find($template->location_id);

                if ($location !== null) {
                    $template->tenant_id = $location->tenant_id;
                }
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaign::class, 'review_request_template_id');
    }
}
