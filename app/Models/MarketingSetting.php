<?php

namespace App\Models;

use App\Constants\MarketingApprovalMode;
use App\Constants\MarketingPlatform;
use Illuminate\Database\Eloquent\Model;

/**
 * Singleton row holding Greplio corporate marketing configuration.
 */
class MarketingSetting extends Model
{
    protected $fillable = [
        'brand_name',
        'website_url',
        'positioning',
        'promise',
        'primary_cta',
        'primary_cta_url',
        'audience',
        'tone',
        'social_automation_enabled',
        'social_frequency_days',
        'social_preferred_time',
        'social_enabled_platforms',
        'social_approval_mode',
        'social_image_generation',
        'social_pillar_rotation',
        'blog_social_promotion',
        'blog_automation_enabled',
        'blog_frequency_days',
        'blog_preferred_time',
        'blog_approval_mode',
        'blog_cover_image',
        'automation_paused',
        'timezone',
        'duplicate_window_days',
        'utm_campaign',
        'next_social_due_at',
        'next_blog_due_at',
    ];

    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'tone' => 'array',
            'social_enabled_platforms' => 'array',
            'social_automation_enabled' => 'boolean',
            'social_image_generation' => 'boolean',
            'social_pillar_rotation' => 'boolean',
            'blog_social_promotion' => 'boolean',
            'blog_automation_enabled' => 'boolean',
            'blog_cover_image' => 'boolean',
            'automation_paused' => 'boolean',
            'social_frequency_days' => 'integer',
            'blog_frequency_days' => 'integer',
            'duplicate_window_days' => 'integer',
            'next_social_due_at' => 'datetime',
            'next_blog_due_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1]);
    }

    public function approvalMode(): MarketingApprovalMode
    {
        return MarketingApprovalMode::tryFrom((string) $this->social_approval_mode)
            ?? MarketingApprovalMode::DRAFT_FOR_REVIEW;
    }

    public function blogApprovalMode(): MarketingApprovalMode
    {
        return MarketingApprovalMode::tryFrom((string) $this->blog_approval_mode)
            ?? MarketingApprovalMode::DRAFT_FOR_REVIEW;
    }

    /**
     * @return array<int, string>
     */
    public function enabledPlatforms(): array
    {
        $platforms = $this->social_enabled_platforms;

        if (! is_array($platforms) || $platforms === []) {
            return array_map(
                static fn (MarketingPlatform $platform): string => $platform->value,
                MarketingPlatform::v1Defaults(),
            );
        }

        return array_values(array_filter(
            $platforms,
            static fn ($platform): bool => is_string($platform)
                && MarketingPlatform::tryFrom($platform) !== null,
        ));
    }

    public function resolvedTimezone(): string
    {
        $configured = $this->timezone ?: (string) config('services.greplio.marketing.timezone', config('app.timezone', 'UTC'));

        return $configured !== '' ? $configured : 'UTC';
    }

    public function resolvedUtmCampaign(): string
    {
        return $this->utm_campaign
            ?: (string) config('services.greplio.marketing.utm.campaign', 'greplio-marketing');
    }
}
