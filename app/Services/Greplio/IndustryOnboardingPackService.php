<?php

namespace App\Services\Greplio;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\ReputationTaskType;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\Tenant;
use InvalidArgumentException;

class IndustryOnboardingPackService
{
    public function __construct(
        private BrandVoiceSettingsService $brandVoiceSettingsService
    ) {}

    /**
     * @return array{
     *     industry: string,
     *     default_risk_keywords: array<int, string>,
     *     default_brand_voice_tone: string,
     *     default_qr_review_request_wording: string,
     *     default_recommended_task_templates: array<int, array<string, string>>,
     *     compliance_notes: string|null
     * }
     */
    public function defaultsFor(string $industry): array
    {
        if (! in_array($industry, IndustryBusinessType::values(), true)) {
            throw new InvalidArgumentException("Unsupported industry [{$industry}].");
        }

        $defaults = array_replace_recursive($this->baseDefaults(), $this->industryOverrides()[$industry] ?? []);
        $defaults['industry'] = $industry;

        return $defaults;
    }

    /**
     * @param  array{overwrite_brand_voice?: bool, apply_brand_voice?: bool, metadata?: array<string, mixed>}  $options
     */
    public function applyDefaultsToTenant(Tenant $tenant, string $industry, array $options = []): IndustryOnboardingSetting
    {
        $defaults = $this->defaultsFor($industry);
        $existingSetting = IndustryOnboardingSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();
        $metadata = array_replace(
            $existingSetting?->metadata ?? [],
            $options['metadata'] ?? [],
        );

        $setting = IndustryOnboardingSetting::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
        ], [
            'industry' => $industry,
            'default_risk_keywords' => $defaults['default_risk_keywords'],
            'default_brand_voice_tone' => $defaults['default_brand_voice_tone'],
            'default_qr_review_request_wording' => $defaults['default_qr_review_request_wording'],
            'default_recommended_task_templates' => $defaults['default_recommended_task_templates'],
            'compliance_notes' => $defaults['compliance_notes'],
            'applied_at' => now(),
            'metadata' => $metadata,
        ]);

        if (($options['apply_brand_voice'] ?? true) === true) {
            $this->applyBrandVoiceDefaults($tenant, $defaults, (bool) ($options['overwrite_brand_voice'] ?? false));
        }

        return $setting->refresh();
    }

    /**
     * @return array<int, string>
     */
    public function industryKeywordsForTenant(Tenant $tenant): array
    {
        $setting = IndustryOnboardingSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        return $setting?->default_risk_keywords ?? [];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function defaultTaskTemplatesForTenant(Tenant $tenant): array
    {
        $setting = IndustryOnboardingSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        return $setting?->default_recommended_task_templates ?? [];
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function applyBrandVoiceDefaults(Tenant $tenant, array $defaults, bool $overwrite): ?BrandVoiceSetting
    {
        if (! $overwrite && $this->brandVoiceSettingsService->settingForTenant($tenant) !== null) {
            return null;
        }

        return $this->brandVoiceSettingsService->updateForTenant($tenant, [
            'tone' => $defaults['default_brand_voice_tone'],
            'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
            'approved_phrases' => [],
            'forbidden_phrases' => [],
            'compliance_notes' => $defaults['compliance_notes'],
            'default_apology_style' => 'Acknowledge concerns, thank the reviewer, and invite a direct follow-up when appropriate.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseDefaults(): array
    {
        return [
            'default_risk_keywords' => [
                'unsafe',
                'unprofessional',
                'complaint',
                'refund',
                'lawsuit',
            ],
            'default_brand_voice_tone' => BrandVoiceTone::PROFESSIONAL,
            'default_qr_review_request_wording' => 'We’d love your honest feedback.',
            'default_recommended_task_templates' => [
                [
                    'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
                    'title' => 'Reply to unanswered reviews',
                    'description' => 'Review and respond to recent unanswered reviews.',
                ],
                [
                    'task_type' => ReputationTaskType::SEND_REVIEW_REQUESTS,
                    'title' => 'Send review requests',
                    'description' => 'Ask recent customers for honest feedback using approved wording.',
                ],
                [
                    'task_type' => ReputationTaskType::REVIEW_RISK_ALERTS,
                    'title' => 'Review risk alerts',
                    'description' => 'Check open risk alerts and decide next steps.',
                ],
            ],
            'compliance_notes' => 'Keep responses factual, respectful, and neutral. Do not incentivize positive reviews.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function industryOverrides(): array
    {
        return [
            IndustryBusinessType::HEALTHCARE => $this->safeCareDefaults(['patient', 'HIPAA', 'medical advice']),
            IndustryBusinessType::DENTAL => $this->safeCareDefaults(['patient', 'treatment', 'pain']),
            IndustryBusinessType::MED_SPA => $this->safeCareDefaults(['treatment', 'reaction', 'procedure']),
            IndustryBusinessType::VETERINARY => $this->safeCareDefaults(['pet injury', 'misdiagnosis', 'emergency']),
            IndustryBusinessType::LAW_FIRM => [
                'default_risk_keywords' => ['bar complaint', 'malpractice', 'confidential', 'lawsuit'],
                'default_brand_voice_tone' => BrandVoiceTone::LEGAL_SAFE,
                'compliance_notes' => 'Do not discuss confidential client matters or provide legal advice.',
            ],
            IndustryBusinessType::FINANCIAL_ADVISOR => [
                'default_risk_keywords' => ['losses', 'fraud', 'SEC', 'FINRA', 'complaint'],
                'default_brand_voice_tone' => BrandVoiceTone::LEGAL_SAFE,
                'compliance_notes' => 'Do not provide financial advice, performance guarantees, or account-specific details.',
            ],
            IndustryBusinessType::ACCOUNTING_FIRM => [
                'default_risk_keywords' => ['IRS', 'audit', 'penalty', 'deadline', 'confidential'],
                'default_brand_voice_tone' => BrandVoiceTone::LEGAL_SAFE,
            ],
            IndustryBusinessType::HOTEL => $this->hospitalityDefaults(['dirty room', 'bed bugs', 'unsafe', 'refund']),
            IndustryBusinessType::RESTAURANT => $this->hospitalityDefaults(['food poisoning', 'sick', 'health department', 'undercooked']),
            IndustryBusinessType::CAFE => $this->hospitalityDefaults(['sick', 'dirty', 'rude', 'refund']),
            IndustryBusinessType::BAR_PUB => $this->hospitalityDefaults(['unsafe', 'harassment', 'overserved', 'security']),
            IndustryBusinessType::RETAIL => [
                'default_risk_keywords' => ['return refused', 'defective', 'counterfeit', 'chargeback'],
                'default_brand_voice_tone' => BrandVoiceTone::FRIENDLY,
            ],
            IndustryBusinessType::ECOMMERCE => [
                'default_risk_keywords' => ['chargeback', 'not delivered', 'counterfeit', 'refund'],
                'default_brand_voice_tone' => BrandVoiceTone::FRIENDLY,
            ],
            IndustryBusinessType::GYM => $this->fitnessDefaults(['injury', 'unsafe equipment', 'contract', 'cancel membership']),
            IndustryBusinessType::FITNESS_STUDIO => $this->fitnessDefaults(['injury', 'unsafe', 'billing', 'cancel membership']),
            IndustryBusinessType::YOGA_STUDIO => $this->fitnessDefaults(['injury', 'unsafe', 'instructor', 'billing']),
            IndustryBusinessType::MARTIAL_ARTS => $this->fitnessDefaults(['injury', 'unsafe', 'bullying', 'contract']),
            IndustryBusinessType::B2B_SERVICES => [
                'default_risk_keywords' => ['breach', 'SLA', 'contract', 'confidential'],
                'default_brand_voice_tone' => BrandVoiceTone::PROFESSIONAL,
            ],
            IndustryBusinessType::B2C_SERVICES => [
                'default_risk_keywords' => ['refund', 'rude', 'no show', 'unsafe'],
                'default_brand_voice_tone' => BrandVoiceTone::FRIENDLY,
            ],
            IndustryBusinessType::PROFESSIONAL_SERVICES => [
                'default_risk_keywords' => ['confidential', 'missed deadline', 'breach', 'complaint'],
                'default_brand_voice_tone' => BrandVoiceTone::PROFESSIONAL,
            ],
            IndustryBusinessType::LOCAL_SERVICES => $this->homeServiceDefaults(['no show', 'damage', 'unsafe', 'overcharged']),
            IndustryBusinessType::HOME_SERVICES => $this->homeServiceDefaults(['damage', 'unsafe', 'overcharged', 'no show']),
            IndustryBusinessType::PLUMBER => $this->homeServiceDefaults(['leak', 'damage', 'overcharged', 'unsafe']),
            IndustryBusinessType::ELECTRICIAN => $this->homeServiceDefaults(['fire hazard', 'unsafe wiring', 'damage', 'overcharged']),
            IndustryBusinessType::HVAC => $this->homeServiceDefaults(['no heat', 'unsafe', 'carbon monoxide', 'overcharged']),
            IndustryBusinessType::ROOFING => $this->homeServiceDefaults(['leak', 'damage', 'warranty', 'unsafe']),
            IndustryBusinessType::CLEANING_SERVICES => $this->homeServiceDefaults(['theft', 'damage', 'unsafe chemicals', 'no show']),
            IndustryBusinessType::MOVING_COMPANY => $this->homeServiceDefaults(['damage', 'missing item', 'late', 'overcharged']),
            IndustryBusinessType::PEST_CONTROL => $this->homeServiceDefaults(['unsafe chemicals', 'infestation', 'sick', 'damage']),
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, mixed>
     */
    private function safeCareDefaults(array $keywords): array
    {
        return [
            'default_risk_keywords' => array_merge(['privacy', 'confidential', 'unsafe'], $keywords),
            'default_brand_voice_tone' => BrandVoiceTone::HEALTHCARE_SAFE,
            'compliance_notes' => 'Do not include patient details, protected health information, diagnoses, or treatment advice.',
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, mixed>
     */
    private function hospitalityDefaults(array $keywords): array
    {
        return [
            'default_risk_keywords' => $keywords,
            'default_brand_voice_tone' => BrandVoiceTone::HOSPITALITY_STYLE,
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, mixed>
     */
    private function fitnessDefaults(array $keywords): array
    {
        return [
            'default_risk_keywords' => $keywords,
            'default_brand_voice_tone' => BrandVoiceTone::WARM,
            'compliance_notes' => 'Do not provide medical advice or make safety guarantees.',
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, mixed>
     */
    private function homeServiceDefaults(array $keywords): array
    {
        return [
            'default_risk_keywords' => $keywords,
            'default_brand_voice_tone' => BrandVoiceTone::PROFESSIONAL,
        ];
    }
}
