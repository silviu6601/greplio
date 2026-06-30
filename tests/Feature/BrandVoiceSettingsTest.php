<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\CreateBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\EditBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\ListBrandVoiceSettings;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\BrandVoiceSettingsService;
use App\Services\Greplio\ReviewReplyDraftService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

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

    public function test_brand_voice_page_shows_merged_safe_fields_and_hides_platform_controls(): void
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

        $response = $this->get(BrandVoiceSettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Brand Voice')
            ->assertSee('Tell Greplio what kind of business this is, how replies should sound, and when AI draft replies are allowed.')
            ->assertSee('Business &amp; reply style', false)
            ->assertSee('AI draft rules')
            ->assertSee('Publishing safety')
            ->assertSee('Business type')
            ->assertSee('Greplio uses this to choose safer reply examples and review language.')
            ->assertSee('Tone')
            ->assertSee('Calm, warm, casual, professional')
            ->assertSee('Response length')
            ->assertSee('Approved phrases')
            ->assertSee('Forbidden phrases')
            ->assertSee('Compliance notes')
            ->assertSee('Default apology style')
            ->assertSee('Enable AI draft replies')
            ->assertSee('Approval mode')
            ->assertSee('Require approval for ratings at or below')
            ->assertSee('Allow AI for high-risk reviews')
            ->assertSee('Allow AI for critical-risk reviews')
            ->assertSee('AI drafts are never auto-posted. A person must review and publish replies manually.')
            ->assertDontSeeText('Provider')
            ->assertDontSeeText('Model')
            ->assertDontSeeText('Prompt Version')
            ->assertDontSeeText('Reasoning Effort')
            ->assertDontSeeText('Max Output Tokens')
            ->assertDontSeeText('SEO Mode')
            ->assertDontSeeText('Platform Secret')
            ->assertDontSeeText('OpenAI API key configured')
            ->assertDontSeeText('Reply Style')
            ->assertDontSeeText('AI Draft Rules');

        $text = preg_replace('/\s+/', ' ', strip_tags($response->baseResponse->getContent()));

        $this->assertSame(1, substr_count($text, 'Approved phrases'));
        $this->assertSame(1, substr_count($text, 'Forbidden phrases'));
    }

    public function test_brand_voice_navigation_url_points_to_index_page(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $navigationUrl = BrandVoiceSettingResource::getNavigationUrl();

        $this->assertStringEndsWith('/brand-voice-settings', $navigationUrl);
        $this->assertStringNotContainsString('/edit', $navigationUrl);

        $this->get($navigationUrl)
            ->assertSuccessful()
            ->assertSee('Brand Voice');
    }

    public function test_brand_voice_table_edit_action_points_to_edit_page(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $brandVoice = BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $editUrl = BrandVoiceSettingResource::getUrl('edit', ['record' => $brandVoice], true, 'dashboard', tenant: $tenant);

        Livewire::test(ListBrandVoiceSettings::class)
            ->assertTableActionExists('edit', fn ($action): bool => $action->getUrl() === $editUrl, $brandVoice);

        $this->assertStringEndsWith("/brand-voice-settings/{$brandVoice->id}/edit", $editUrl);

        $this->get($editUrl)
            ->assertSuccessful()
            ->assertSee('Brand Voice');
    }

    public function test_brand_voice_create_page_defaults_to_calm_warm_casual_professional_tone(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertArrayHasKey(BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL, BrandVoiceTone::options());

        Livewire::test(CreateBrandVoiceSetting::class)
            ->assertSchemaStateSet([
                'tone' => BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL,
            ]);
    }

    public function test_industry_onboarding_settings_support_metadata(): void
    {
        $tenant = $this->createTenant();

        $this->assertTrue(Schema::hasColumn('industry_onboarding_settings', 'metadata'));

        $setting = IndustryOnboardingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => [
                'source' => 'manually_selected',
            ],
        ]);

        $this->assertSame(['source' => 'manually_selected'], $setting->refresh()->metadata);
    }

    public function test_authorized_tenant_admin_can_create_brand_voice_and_ai_draft_rules_together(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(CreateBrandVoiceSetting::class)
            ->fillForm([
                'industry' => IndustryBusinessType::RESTAURANT,
                'tone' => BrandVoiceTone::WARM,
                'response_length_preference' => BrandVoiceResponseLength::SHORT,
                'approved_phrases' => ['Thank you for visiting'],
                'forbidden_phrases' => ['No problem'],
                'compliance_notes' => 'Avoid guarantees.',
                'default_apology_style' => 'Acknowledge the concern and invite a direct follow-up.',
                'ai_enabled' => true,
                'ai_approval_mode' => AiReplySetting::APPROVAL_ALWAYS_REVIEW,
                'ai_require_approval_for_rating_lte' => 2,
                'ai_allow_ai_for_high_risk' => true,
                'ai_allow_ai_for_critical_risk' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $aiRules = AiReplySetting::query()->where('tenant_id', $tenant->id)->whereNull('location_id')->firstOrFail();

        $this->assertSame(BrandVoiceTone::WARM, $brandVoice->tone);
        $this->assertSame(['Thank you for visiting'], $brandVoice->approved_phrases);
        $this->assertTrue($aiRules->enabled);
        $this->assertSame(AiReplySetting::APPROVAL_ALWAYS_REVIEW, $aiRules->approval_mode);
        $this->assertSame(2, $aiRules->require_approval_for_rating_lte);
        $this->assertTrue($aiRules->allow_ai_for_high_risk);
        $this->assertFalse($aiRules->allow_ai_for_critical_risk);
    }

    public function test_authorized_tenant_admin_can_edit_brand_voice_and_ai_draft_rules_together(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $brandVoice = BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => BrandVoiceTone::PROFESSIONAL,
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'enabled' => false,
            'approved_phrases' => ['Legacy approved'],
            'forbidden_phrases' => ['Legacy forbidden'],
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(EditBrandVoiceSetting::class, ['record' => $brandVoice->id])
            ->fillForm([
                'industry' => IndustryBusinessType::OTHER,
                'tone' => BrandVoiceTone::LUXURY,
                'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
                'approved_phrases' => ['We appreciate your visit'],
                'forbidden_phrases' => ['Cheap'],
                'compliance_notes' => 'Use polished language.',
                'default_apology_style' => 'Offer a direct follow-up.',
                'ai_enabled' => true,
                'ai_approval_mode' => AiReplySetting::APPROVAL_HIGH_RISK_ONLY,
                'ai_require_approval_for_rating_lte' => 4,
                'ai_allow_ai_for_high_risk' => false,
                'ai_allow_ai_for_critical_risk' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $aiRules = AiReplySetting::query()->where('tenant_id', $tenant->id)->whereNull('location_id')->firstOrFail();

        $this->assertSame(BrandVoiceTone::LUXURY, $brandVoice->refresh()->tone);
        $this->assertSame(['Cheap'], $brandVoice->forbidden_phrases);
        $this->assertTrue($aiRules->enabled);
        $this->assertSame(AiReplySetting::APPROVAL_HIGH_RISK_ONLY, $aiRules->approval_mode);
        $this->assertSame(4, $aiRules->require_approval_for_rating_lte);
        $this->assertFalse($aiRules->allow_ai_for_high_risk);
        $this->assertSame([], $aiRules->approved_phrases);
        $this->assertSame([], $aiRules->forbidden_phrases);
    }

    public function test_brand_voice_edit_page_loads_with_valid_tone(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $brandVoice = BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => BrandVoiceTone::FRIENDLY,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(EditBrandVoiceSetting::class, ['record' => $brandVoice->id])
            ->assertOk()
            ->assertSchemaStateSet([
                'tone' => BrandVoiceTone::FRIENDLY,
            ]);
    }

    public function test_brand_voice_edit_page_normalizes_legacy_custom_tone_and_preserves_other_fields(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        IndustryOnboardingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'industry' => IndustryBusinessType::RESTAURANT,
        ]);
        $brandVoice = BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'Friendly, calm, professional, premium...',
            'approved_phrases' => ['Thank you for visiting'],
            'forbidden_phrases' => ['No problem'],
            'compliance_notes' => 'Avoid guarantees.',
            'default_apology_style' => 'Acknowledge concerns without admitting fault.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(EditBrandVoiceSetting::class, ['record' => $brandVoice->id])
            ->assertOk()
            ->assertSchemaStateSet([
                'tone' => BrandVoiceTone::PREMIUM,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $brandVoice->refresh();

        $this->assertSame(BrandVoiceTone::PREMIUM, $brandVoice->tone);
        $this->assertSame(['Thank you for visiting'], $brandVoice->approved_phrases);
        $this->assertSame(['No problem'], $brandVoice->forbidden_phrases);
        $this->assertSame('Avoid guarantees.', $brandVoice->compliance_notes);
        $this->assertSame('Acknowledge concerns without admitting fault.', $brandVoice->default_apology_style);
        $this->assertSame(IndustryBusinessType::RESTAURANT, IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->firstOrFail()->industry);
    }

    public function test_unauthorized_user_cannot_manage_brand_voice(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertFalse(BrandVoiceSettingResource::canAccess());

        $this->withExceptionHandling()
            ->get(BrandVoiceSettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant))
            ->assertForbidden();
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
