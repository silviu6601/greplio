<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\BrandVoiceSettingsService;
use App\Services\Greplio\ReviewReplyDraftService;
use Filament\Facades\Filament;

class BrandVoiceSettingsTest extends FeatureTest
{
    public function test_tenant_can_create_and_update_brand_voice_settings(): void
    {
        $tenant = $this->createTenant();
        $service = app(BrandVoiceSettingsService::class);

        $setting = $service->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::WARM,
            'response_length_preference' => BrandVoiceResponseLength::SHORT,
            'approved_phrases' => ['Thank you for choosing us'],
            'forbidden_phrases' => ['No problem'],
            'compliance_notes' => 'Avoid guarantees.',
            'default_apology_style' => 'Acknowledge concerns without admitting fault.',
        ]);

        $this->assertTrue($setting->tenant->is($tenant));
        $this->assertSame(BrandVoiceTone::WARM, $setting->tone);

        $updatedSetting = $service->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::LUXURY,
            'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
            'approved_phrases' => ['We appreciate your visit'],
            'forbidden_phrases' => ['Cheap'],
            'compliance_notes' => 'Use polished language.',
            'default_apology_style' => 'Offer a concierge-style follow-up.',
        ]);

        $this->assertTrue($updatedSetting->is($setting));
        $this->assertSame(BrandVoiceTone::LUXURY, $updatedSetting->tone);
        $this->assertSame(['We appreciate your visit'], $updatedSetting->approved_phrases);
        $this->assertSame(1, BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_brand_voice_settings_are_tenant_isolated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();

        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenantA->id,
            'tone' => BrandVoiceTone::FRIENDLY,
        ]);
        $tenantBSetting = BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenantB->id,
            'tone' => BrandVoiceTone::LEGAL_SAFE,
        ]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $settingIds = BrandVoiceSettingResource::getEloquentQuery()->pluck('id');

        $this->assertFalse($settingIds->contains($tenantBSetting->id));
        $this->assertSame(1, $settingIds->count());
    }

    public function test_reply_style_page_shows_safe_fields_and_hides_platform_controls(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        IndustryOnboardingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'industry' => IndustryBusinessType::RESTAURANT,
            'metadata' => [
                'source' => 'suggested_from_first_location',
            ],
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->get(BrandVoiceSettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Reply Style')
            ->assertSee('Tell Greplio what kind of business this is and how review replies should sound.')
            ->assertSee('Business type')
            ->assertSee('Greplio uses this to choose safer reply examples, risk keywords, and review request language.')
            ->assertSee('Suggested from first Google location')
            ->assertSee('Tone')
            ->assertSee('Response Length')
            ->assertSee('Approved Phrases')
            ->assertSee('Forbidden Phrases')
            ->assertSee('Compliance Notes')
            ->assertSee('Default Apology Style')
            ->assertDontSeeText('Provider')
            ->assertDontSeeText('Model')
            ->assertDontSeeText('Prompt Version')
            ->assertDontSeeText('Max Output Tokens')
            ->assertDontSeeText('Platform Secret');
    }

    public function test_forbidden_phrases_are_stored(): void
    {
        $tenant = $this->createTenant();

        $setting = app(BrandVoiceSettingsService::class)->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::HEALTHCARE_SAFE,
            'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
            'approved_phrases' => [],
            'forbidden_phrases' => ['guaranteed cure', 'no problem'],
            'compliance_notes' => 'Do not provide medical advice.',
            'default_apology_style' => 'Express empathy and suggest contacting the office.',
        ]);

        $this->assertSame(['guaranteed cure', 'no problem'], $setting->forbidden_phrases);
    }

    public function test_review_reply_draft_service_can_use_brand_voice_summary(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Jordan',
            'rating' => 5,
            'is_answered' => false,
            'owner_reply_text' => null,
        ]);

        app(BrandVoiceSettingsService::class)->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::HOSPITALITY_STYLE,
            'response_length_preference' => BrandVoiceResponseLength::SHORT,
            'approved_phrases' => ['We hope to welcome you again soon'],
            'forbidden_phrases' => ['No worries'],
            'compliance_notes' => 'Keep replies gracious.',
            'default_apology_style' => 'Thank guests and invite a direct follow-up.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createDraftForReview($review, [
            'tenant' => $tenant,
        ]);

        $this->assertNotNull($draft);
        $this->assertSame(BrandVoiceTone::HOSPITALITY_STYLE, $draft->metadata['brand_voice_tone']);
        $this->assertStringContainsString('avoid phrases: No worries', $draft->metadata['brand_voice_summary']);
        $this->assertStringContainsString('kind review', $draft->draft_text);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
