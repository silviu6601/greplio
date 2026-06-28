<?php

namespace App\Models;

use App\Constants\IndustryBusinessType;
use Database\Factories\IndustryOnboardingSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IndustryOnboardingSetting extends Model
{
    /** @use HasFactory<IndustryOnboardingSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'industry',
        'default_risk_keywords',
        'default_brand_voice_tone',
        'default_qr_review_request_wording',
        'default_recommended_task_templates',
        'compliance_notes',
        'applied_at',
        'metadata',
    ];

    protected $attributes = [
        'industry' => IndustryBusinessType::OTHER,
    ];

    protected function casts(): array
    {
        return [
            'default_risk_keywords' => 'array',
            'default_recommended_task_templates' => 'array',
            'applied_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
