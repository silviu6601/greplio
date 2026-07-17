<?php

namespace App\Models;

use Database\Factories\AiReplySettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiReplySetting extends Model
{
    /** @use HasFactory<AiReplySettingFactory> */
    use HasFactory;

    public const PROVIDER_OPENAI = 'openai';

    public const SEO_OFF = 'off';

    public const SEO_LIGHT = 'light';

    public const SEO_BALANCED = 'balanced';

    public const SEO_STRICT_GROUNDED = 'strict_grounded';

    public const APPROVAL_ALWAYS_REVIEW = 'always_review';

    public const APPROVAL_HIGH_RISK_ONLY = 'high_risk_only';

    public const APPROVAL_LOW_RISK_AUTO_DRAFT_ONLY = 'low_risk_auto_draft_only';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'enabled',
        'provider',
        'model',
        'prompt_version',
        'reasoning_effort',
        'max_output_tokens',
        'max_length',
        'seo_mode',
        'tone',
        'approval_mode',
        'allow_ai_for_high_risk',
        'allow_ai_for_critical_risk',
        'require_approval_for_rating_lte',
        'forbidden_phrases',
        'approved_phrases',
        'reply_contact_email',
        'reply_contact_phone',
        'reply_contact_label',
        'offline_resolution_enabled',
        'metadata',
    ];

    protected $attributes = [
        'enabled' => false,
        'provider' => self::PROVIDER_OPENAI,
        'prompt_version' => 'v1',
        'reasoning_effort' => 'low',
        'max_length' => 900,
        'seo_mode' => self::SEO_BALANCED,
        'approval_mode' => self::APPROVAL_ALWAYS_REVIEW,
        'allow_ai_for_high_risk' => true,
        'allow_ai_for_critical_risk' => false,
        'require_approval_for_rating_lte' => 3,
        'reply_contact_label' => 'management team',
        'offline_resolution_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'max_output_tokens' => 'integer',
            'max_length' => 'integer',
            'allow_ai_for_high_risk' => 'boolean',
            'allow_ai_for_critical_risk' => 'boolean',
            'require_approval_for_rating_lte' => 'integer',
            'forbidden_phrases' => 'array',
            'approved_phrases' => 'array',
            'offline_resolution_enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (AiReplySetting $setting) {
            if ($setting->location_id !== null) {
                $locationTenantId = Location::query()
                    ->whereKey($setting->location_id)
                    ->value('tenant_id');

                if ((int) $locationTenantId !== (int) $setting->tenant_id) {
                    throw new \InvalidArgumentException('AI reply setting location must belong to the setting tenant.');
                }
            }

            $duplicateExists = self::query()
                ->where('tenant_id', $setting->tenant_id)
                ->when(
                    $setting->location_id === null,
                    fn ($query) => $query->whereNull('location_id'),
                    fn ($query) => $query->where('location_id', $setting->location_id),
                )
                ->when($setting->exists, fn ($query) => $query->whereKeyNot($setting->getKey()))
                ->exists();

            if ($duplicateExists) {
                throw new \InvalidArgumentException('AI reply setting already exists for this tenant and location.');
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

    /**
     * @return array<string, string>
     */
    public static function seoModeOptions(): array
    {
        return [
            self::SEO_OFF => 'Off',
            self::SEO_LIGHT => 'Light',
            self::SEO_BALANCED => 'Balanced',
            self::SEO_STRICT_GROUNDED => 'Strict grounded',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function approvalModeOptions(): array
    {
        return [
            self::APPROVAL_ALWAYS_REVIEW => 'Always review',
            self::APPROVAL_HIGH_RISK_ONLY => 'High risk only',
            self::APPROVAL_LOW_RISK_AUTO_DRAFT_ONLY => 'Low risk auto draft only',
        ];
    }
}
