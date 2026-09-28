<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewRiskCategory;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\BrandVoiceSettingsService;
use App\Services\Greplio\IndustryOnboardingPackService;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewSyncService;
use Filament\Facades\Filament;

class IndustryOnboardingPacksTest extends FeatureTest
{
    public function test_tenant_can_select_industry_business_type(): void
    {
        $tenant = $this->createTenant();

        $setting = app(IndustryOnboardingPackService::class)->applyDefaultsToTenant(
            $tenant,
            IndustryBusinessType::RETAIL,
        );

        $this->assertTrue($setting->tenant->is($tenant));
        $this->assertSame(IndustryBusinessType::RETAIL, $setting->industry);
        $this->assertNotEmpty($setting->default_risk_keywords);
        $this->assertSame('We’d love your honest feedback.', $setting->default_qr_review_request_wording);
    }

    public function test_generic_business_types_have_defaults(): void
    {
        $service = app(IndustryOnboardingPackService::class);

        foreach ([
            IndustryBusinessType::RETAIL,
            IndustryBusinessType::GYM,
            IndustryBusinessType::B2B_SERVICES,
            IndustryBusinessType::B2C_SERVICES,
            IndustryBusinessType::PROFESSIONAL_SERVICES,
        ] as $industry) {
            $defaults = $service->defaultsFor($industry);

            $this->assertSame($industry, $defaults['industry']);
            $this->assertNotEmpty($defaults['default_risk_keywords']);
            $this->assertNotEmpty($defaults['default_brand_voice_tone']);
            $this->assertNotEmpty($defaults['default_recommended_task_templates']);
        }
    }

    public function test_industry_defaults_are_tenant_isolated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();

        $tenantASetting = app(IndustryOnboardingPackService::class)->applyDefaultsToTenant($tenantA, IndustryBusinessType::RETAIL);
        $tenantBSetting = app(IndustryOnboardingPackService::class)->applyDefaultsToTenant($tenantB, IndustryBusinessType::GYM);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $settingIds = IndustryOnboardingSettingResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($settingIds->contains($tenantASetting->id));
        $this->assertFalse($settingIds->contains($tenantBSetting->id));
    }

    public function test_applying_defaults_creates_or_updates_brand_voice_only_when_missing_or_explicitly_requested(): void
    {
        $tenant = $this->createTenant();
        $service = app(IndustryOnboardingPackService::class);

        $service->applyDefaultsToTenant($tenant, IndustryBusinessType::HEALTHCARE);
        $createdBrandVoice = BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->first();

        $this->assertNotNull($createdBrandVoice);
        $this->assertSame(BrandVoiceTone::HEALTHCARE_SAFE, $createdBrandVoice->tone);

        app(BrandVoiceSettingsService::class)->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::LUXURY,
        ]);

        $service->applyDefaultsToTenant($tenant, IndustryBusinessType::LAW_FIRM);
        $this->assertSame(BrandVoiceTone::LUXURY, BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->first()->tone);

        $service->applyDefaultsToTenant($tenant, IndustryBusinessType::LAW_FIRM, [
            'overwrite_brand_voice' => true,
        ]);

        $this->assertSame(BrandVoiceTone::LEGAL_SAFE, BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->first()->tone);
    }

    public function test_industry_risk_keywords_flow_into_review_classification(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(IndustryOnboardingPackService::class)->applyDefaultsToTenant($tenant, IndustryBusinessType::RETAIL);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            [
                'external_review_id' => 'retail-industry-keyword-review',
                'rating' => 5,
                'review_text' => 'The return refused experience was frustrating.',
                'is_answered' => false,
            ],
        ]));

        $review = Review::query()->where('external_review_id', 'retail-industry-keyword-review')->first();
        $alert = ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('review_id', $review->id)
            ->where('category', ReviewRiskCategory::INDUSTRY_KEYWORD)
            ->first();

        $this->assertTrue($review->is_risky);
        $this->assertNotNull($alert);
        $this->assertSame('return refused', $alert->matched_keyword);
    }

    public function test_default_task_templates_are_available_for_reputation_tasks(): void
    {
        $tenant = $this->createTenant();

        app(IndustryOnboardingPackService::class)->applyDefaultsToTenant($tenant, IndustryBusinessType::B2B_SERVICES);

        $templates = app(ReputationTaskService::class)->defaultTaskTemplatesForTenant($tenant);

        $this->assertNotEmpty($templates);
        $this->assertContains(ReputationTaskType::REPLY_TO_REVIEWS, collect($templates)->pluck('task_type')->all());
        $this->assertContains(ReputationTaskType::SEND_REVIEW_REQUESTS, collect($templates)->pluck('task_type')->all());
    }

    private function provider(array $reviews): ReviewProviderInterface
    {
        return new class($reviews) implements ReviewProviderInterface
        {
            public function __construct(
                private array $reviews
            ) {}

            public function providerSlug(): string
            {
                return 'industry-onboarding-test';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                return array_map(fn (array $review): array => array_merge([
                    'external_review_id' => fake()->uuid(),
                    'reviewer_name' => 'Customer',
                    'rating' => 5,
                    'rating_max' => 5,
                    'review_text' => 'Helpful service.',
                    'reviewed_at' => now(),
                    'owner_reply_text' => null,
                    'owner_replied_at' => null,
                    'is_answered' => false,
                    'synced_at' => now(),
                    'raw_payload' => [
                        'source' => 'industry-onboarding-test',
                    ],
                ], $review), $this->reviews);
            }
        };
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
