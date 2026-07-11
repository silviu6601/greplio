<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Models\AiReplySetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Services\Greplio\AiReplySettingsResolver;
use App\Services\Greplio\ReviewReplyDraftService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use ReflectionClass;

class AiReplySettingsTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.reply_draft_provider', 'rule_based');
        config()->set('services.greplio.openai_api_key', null);
        config()->set('services.openai.api_key', null);
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-terra');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        config()->set('services.greplio.ai_reply_prompt_version', 'v-test');
        config()->set('services.greplio.ai_reply_max_length', 900);
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
    }

    public function test_default_review_reply_model_and_reasoning_configuration(): void
    {
        $tenant = $this->createTenant();

        $settings = app(AiReplySettingsResolver::class)->resolve($tenant);

        $this->assertSame('gpt-5.6-terra', $settings->model);
        $this->assertSame('low', $settings->reasoningEffort);
        $this->assertNull($settings->maxOutputTokens);
    }

    public function test_configured_model_overrides_default_and_legacy_tenant_model(): void
    {
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-luna');
        $tenant = $this->createTenant();
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'model' => 'gpt-tenant',
        ]);

        $settings = app(AiReplySettingsResolver::class)->resolve($tenant);

        $this->assertSame('gpt-5.6-luna', $settings->model);
    }

    public function test_tenant_level_settings_resolve(): void
    {
        $this->enableAi();
        $tenant = $this->createTenant();
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'model' => 'gpt-tenant',
            'seo_mode' => AiReplySetting::SEO_STRICT_GROUNDED,
        ]);

        $settings = app(AiReplySettingsResolver::class)->resolve($tenant);

        $this->assertTrue($settings->enabled);
        $this->assertSame('tenant', $settings->source);
        $this->assertSame('gpt-config', $settings->model);
        $this->assertSame(AiReplySetting::SEO_STRICT_GROUNDED, $settings->seoMode);
    }

    public function test_location_level_settings_override_tenant_level(): void
    {
        $this->enableAi();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'model' => 'gpt-tenant',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'model' => 'gpt-location',
            'seo_mode' => AiReplySetting::SEO_LIGHT,
        ]);

        $settings = app(AiReplySettingsResolver::class)->resolve($tenant, $location);

        $this->assertSame('location', $settings->source);
        $this->assertSame('gpt-config', $settings->model);
        $this->assertSame(AiReplySetting::SEO_LIGHT, $settings->seoMode);
    }

    public function test_disabled_setting_forces_rule_based(): void
    {
        $this->enableAi();
        Http::fake();
        $result = $this->analysisResult();
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => false,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertFalse($draft->metadata['ai_attempted']);
        $this->assertSame('tenant', $draft->metadata['ai_reply_setting_source']);
        Http::assertNothingSent();
    }

    public function test_global_disabled_overrides_tenant_enabled(): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-platform-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-config');
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();
        $result = $this->analysisResult();
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'model' => 'gpt-tenant',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertFalse($draft->metadata['ai_reply_settings']['global_ai_enabled']);
        $this->assertFalse($draft->metadata['ai_attempted']);
        Http::assertNothingSent();
    }

    public function test_openai_enabled_uses_configured_model(): void
    {
        $this->enableAi('gpt-5-mini');
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the review of Greplio Test Location. We are glad the coffee stood out.',
            ]),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'none',
            'risk_score' => 5,
            'sentiment' => 'positive',
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'model' => 'gpt-tenant',
            'seo_mode' => AiReplySetting::SEO_STRICT_GROUNDED,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('openai_v2', $draft->source);
        $this->assertSame('gpt-5-mini', $draft->metadata['model']);
        $this->assertFalse($draft->metadata['fallback_used']);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();
            $safeInput = json_decode($data['input'], true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame('gpt-5-mini', $data['model']);
            $this->assertArrayNotHasKey('safe_input', $safeInput);
            $this->assertSame('Great coffee.', data_get($safeInput, 'review_text'));
            $this->assertStringNotContainsString(AiReplySetting::SEO_STRICT_GROUNDED, json_encode($safeInput, JSON_THROW_ON_ERROR));

            return true;
        });
    }

    public function test_missing_model_falls_back_to_rule_based_with_safe_reason(): void
    {
        $this->enableAi(null);
        Http::fake();
        $result = $this->analysisResult();
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'model' => null,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('missing_model', $draft->metadata['fallback_reason']);
        $this->assertTrue($draft->metadata['fallback_used']);
        Http::assertNothingSent();
    }

    public function test_critical_risk_still_attempts_provider(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['output_text' => 'Thank you for sharing this. Please contact us directly so we can understand what happened.']),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 95,
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'allow_ai_for_critical_risk' => false,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('openai_v2', $draft->source);
        $this->assertTrue($draft->requires_approval);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertNull($draft->metadata['fallback_reason']);
        $this->assertTrue($draft->metadata['provider_attempted']);
        Http::assertSentCount(1);
    }

    public function test_high_risk_still_attempts_provider(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['output_text' => 'Thank you for sharing this. Please contact us directly so we can understand what happened.']),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 80,
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'allow_ai_for_high_risk' => false,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('openai_v2', $draft->source);
        $this->assertTrue($draft->requires_approval);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertNull($draft->metadata['fallback_reason']);
        $this->assertTrue($draft->metadata['provider_attempted']);
        Http::assertSentCount(1);
    }

    public function test_rating_lte_threshold_requires_approval(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'none',
            'risk_score' => 5,
            'sentiment' => 'positive',
        ], [
            'rating' => 4,
            'review_text' => 'Good visit.',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => false,
            'require_approval_for_rating_lte' => 4,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertTrue($draft->requires_approval);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
    }

    public function test_seo_mode_is_passed_into_generation_metadata_and_input(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We appreciate you sharing your visit with us.',
            ]),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'none',
            'risk_score' => 5,
            'sentiment' => 'positive',
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'seo_mode' => AiReplySetting::SEO_STRICT_GROUNDED,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame(AiReplySetting::SEO_STRICT_GROUNDED, $draft->metadata['seo_mode']);
        $this->assertSame('tenant', $draft->metadata['ai_reply_setting_source']);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();
            $safeInput = json_decode($data['input'], true, flags: JSON_THROW_ON_ERROR);

            $this->assertArrayNotHasKey('safe_input', $safeInput);
            $this->assertSame('Great visit.', data_get($safeInput, 'review_text'));
            $this->assertStringNotContainsString(AiReplySetting::SEO_STRICT_GROUNDED, json_encode($safeInput, JSON_THROW_ON_ERROR));

            return true;
        });
    }

    public function test_forbidden_phrases_are_sent_as_brand_voice_guidance(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()->push([
                'output_text' => 'Thank you for the kind review. This forbidden phrase should not stay.',
            ])->push([
                'output_text' => 'Thank you for sharing your review. We appreciate it.',
            ]),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'none',
            'risk_score' => 5,
            'sentiment' => 'positive',
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'enabled' => true,
            'forbidden_phrases' => ['forbidden phrase'],
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('ai', $draft->generation_source);
        $this->assertStringNotContainsString('forbidden phrase', $draft->draft_text);
        $this->assertTrue($draft->metadata['quality_retry_succeeded']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['instructions'], 'forbidden phrase'));
    }

    public function test_doctor_command_prints_safe_settings_only(): void
    {
        $this->enableAi();
        $tenant = $this->createTenant();
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'enabled' => true,
            'model' => 'gpt-tenant',
            'seo_mode' => AiReplySetting::SEO_LIGHT,
        ]);

        $this->artisan('greplio:doctor-ai-reply-settings', ['--tenant-id' => $tenant->id])
            ->expectsOutputToContain('global_ai_enabled: yes')
            ->expectsOutputToContain('setting_source: tenant')
            ->expectsOutputToContain('has_platform_api_key: yes')
            ->expectsOutputToContain('model: gpt-config')
            ->expectsOutputToContain('seo_mode: light')
            ->doesntExpectOutputToContain('test-platform-key')
            ->doesntExpectOutputToContain('Authorization')
            ->assertSuccessful();
    }

    public function test_resolver_falls_back_safely_when_settings_table_is_missing(): void
    {
        $tenant = $this->createTenant();

        Schema::shouldReceive('hasTable')
            ->with('ai_reply_settings')
            ->once()
            ->andReturn(false);

        $settings = app(AiReplySettingsResolver::class)->resolve($tenant);

        $this->assertSame('config', $settings->source);
        $this->assertFalse($settings->enabled);
    }

    public function test_reply_draft_generation_can_fallback_when_settings_table_is_missing(): void
    {
        Http::fake();
        $result = $this->analysisResult();

        Schema::shouldReceive('hasTable')
            ->with('ai_reply_settings')
            ->atLeast()
            ->once()
            ->andReturn(false);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('rule_based_v1', $draft->source);
        Http::assertNothingSent();
    }

    public function test_doctor_command_reports_missing_settings_table_safely(): void
    {
        $tenant = $this->createTenant();

        Schema::shouldReceive('hasTable')
            ->with('ai_reply_settings')
            ->atLeast()
            ->once()
            ->andReturn(false);

        $this->artisan('greplio:doctor-ai-reply-settings', ['--tenant-id' => $tenant->id])
            ->expectsOutputToContain('table_exists: no')
            ->doesntExpectOutputToContain('test-platform-key')
            ->doesntExpectOutputToContain('Authorization')
            ->assertSuccessful();
    }

    public function test_doctor_command_scopes_location_to_tenant(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->artisan('greplio:doctor-ai-reply-settings', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $otherLocation->id,
        ])
            ->expectsOutput('No location was found for the provided tenant and location id.')
            ->assertFailed();
    }

    public function test_cross_tenant_location_cannot_be_used_on_setting(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->expectException(InvalidArgumentException::class);

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $otherLocation->id,
        ]);
    }

    public function test_ai_draft_rules_page_shows_safe_controls_and_hides_platform_controls(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(AiReplySettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('AI Draft Rules')
            ->assertSee('Control when Greplio creates AI reply drafts. Drafts are never auto-posted.')
            ->assertSee('Enable AI draft replies')
            ->assertSee('Approval Mode')
            ->assertSee('Publishing Safety')
            ->assertSee('AI drafts are never auto-posted. A person must review and publish replies manually.')
            ->assertDontSeeText('Provider')
            ->assertDontSeeText('Model')
            ->assertDontSeeText('Prompt Version')
            ->assertDontSeeText('Max Output Tokens')
            ->assertDontSeeText('Platform Secret');
    }

    public function test_no_api_key_is_exposed_in_model_serialization_or_ui_source(): void
    {
        $setting = AiReplySetting::factory()->create([
            'metadata' => ['safe' => true],
        ]);
        $serialized = json_encode($setting->toArray(), JSON_THROW_ON_ERROR);
        $resourceSource = file_get_contents((new ReflectionClass(AiReplySettingResource::class))->getFileName());

        $this->assertStringNotContainsString('api_key', strtolower($serialized));
        $this->assertStringNotContainsString('openai_api_key', strtolower($serialized));
        $this->assertStringNotContainsString('api_key', strtolower($resourceSource));
        $this->assertStringNotContainsString('Platform Secret', $resourceSource);
        $this->assertStringContainsString('never auto-posted', $resourceSource);
    }

    private function enableAi(?string $model = 'gpt-config'): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-platform-key');
        config()->set('services.greplio.openai_reply_model', $model);
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
    }

    /**
     * @param  array<string, mixed>  $analysisOverrides
     * @param  array<string, mixed>  $reviewOverrides
     */
    private function analysisResult(array $analysisOverrides = [], array $reviewOverrides = []): ReviewAnalysisResult
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Test Location',
            'city' => 'Austin',
            'state' => 'TX',
            'country' => 'US',
        ]);
        $review = Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'The service was disappointing.',
            'original_language' => 'en',
            'is_answered' => false,
            'has_owner_answer' => false,
            'owner_answer' => null,
            'owner_reply_text' => null,
        ], $reviewOverrides));

        return ReviewAnalysisResult::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_version' => 'v1',
            'sentiment' => 'negative',
            'risk_score' => 75,
            'risk_level' => 'high',
            'reply_needed' => true,
            'detected_language' => 'en',
            'topics' => ['service'],
            'complaint_categories' => ['service'],
            'praise_categories' => [],
            'review_highlights' => [],
            'owner_reply_quality' => 'none',
            'recommended_action' => 'escalate_to_manager',
            'summary' => 'High-risk synthetic review mentioning service. Reply needed.',
            'analyzed_at' => now(),
        ], $analysisOverrides));
    }
}
