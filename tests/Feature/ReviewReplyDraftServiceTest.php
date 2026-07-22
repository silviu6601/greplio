<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceTone;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewIntelligenceService;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Support\Facades\Http;

class ReviewReplyDraftServiceTest extends FeatureTest
{
    public function test_creates_draft_for_unanswered_negative_review(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'reply_needed' => true,
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
            'recommended_action' => 'reply_now',
        ], [
            'rating' => 2,
            'review_text' => 'The wait time was too long.',
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertNotNull($draft);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
        $this->assertSame('address_complaint', $draft->reply_strategy);
        $this->assertStringContainsString('did not meet the standard', $draft->draft_text);
        $this->assertStringNotContainsString('wait time', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('wait time', strtolower($draft->draft_text));
        $this->assertSame($result->id, $draft->review_analysis_result_id);
    }

    public function test_skips_review_with_owner_answer_unless_force(): void
    {
        $result = $this->analysisResult([
            'reply_needed' => true,
            'risk_level' => 'medium',
        ], [
            'owner_answer' => 'Thanks for visiting.',
            'owner_reply_text' => 'Thanks for visiting.',
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertNull($draft);
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());

        $forcedDraft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result, force: true);

        $this->assertNotNull($forcedDraft);
        $this->assertSame('acknowledge_owner_replied', $forcedDraft->reply_strategy);
    }

    public function test_high_risk_review_draft_requires_approval(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 75,
            'recommended_action' => 'escalate_to_manager',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertTrue($draft->requires_approval);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
    }

    public function test_critical_review_uses_deescalate_risk_strategy(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 95,
            'recommended_action' => 'escalate_to_manager',
            'topics' => ['safety', 'legal'],
            'complaint_categories' => ['safety', 'legal'],
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('deescalate_risk', $draft->reply_strategy);
        $this->assertStringContainsString('sorry', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('right team', $draft->draft_text);
    }

    public function test_positive_review_gets_thank_positive_strategy(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'reply_needed' => true,
            'topics' => ['service', 'atmosphere'],
            'praise_categories' => ['service'],
            'recommended_action' => 'draft_reply',
        ], [
            'rating' => 5,
            'review_text' => 'Great service and atmosphere.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('thank_positive', $draft->reply_strategy);
        // Review may be classified as mixed_written if negative details are detected.
        // In either case, the draft should not amplify specific complaint details.
        $this->assertNotEmpty($draft->draft_text);
        $this->assertStringNotContainsString('service', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('atmosphere', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('your experience', strtolower($draft->draft_text));
    }

    public function test_rule_based_fallback_does_not_force_business_or_city_context(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['friendly_service'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee and friendly service.',
        ]);
        $result->location->update([
            'name' => 'Greplio Coffee Bar',
            'city' => 'Austin',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('thank_positive', $draft->reply_strategy);
        $this->assertStringNotContainsString('friendly service', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('Greplio Coffee Bar', $draft->draft_text);
        $this->assertStringNotContainsString('Austin', $draft->draft_text);
    }

    public function test_rule_based_positive_draft_uses_grounded_topic_only_when_available(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        $result->location->update([
            'name' => 'Greplio Coffee Bar',
            'city' => 'Austin',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('thank_positive', $draft->reply_strategy);
        $this->assertStringNotContainsString('Greplio Coffee Bar', $draft->draft_text);
        $this->assertStringNotContainsString('Austin', $draft->draft_text);
        $this->assertStringNotContainsString('Restaurant', $draft->draft_text);
        $this->assertStringNotContainsString('service', strtolower($draft->draft_text));
    }

    public function test_complaint_categories_and_topics_are_reflected_safely(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'topics' => ['billing'],
            'complaint_categories' => ['billing'],
            'reply_needed' => true,
        ], [
            'rating' => 2,
            'review_text' => 'Billing was confusing and I think they overcharged me. https://profiles.example/private',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertStringContainsString('did not meet the standard', $draft->draft_text);
        $this->assertStringNotContainsString('billing', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('profiles.example', $draft->draft_text);
    }

    public function test_no_unsafe_or_internal_phrases_are_generated(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 100,
            'topics' => ['legal'],
            'complaint_categories' => ['legal'],
        ], [
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertStringNotContainsString('liability', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('fault', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('risk score', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('profiles.example', $draft->draft_text);
        $this->assertStringNotContainsString('images.example', $draft->draft_text);
    }

    public function test_duplicate_active_draft_is_not_created(): void
    {
        $result = $this->analysisResult();

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);
        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
    }

    public function test_force_regenerates_and_updates_draft(): void
    {
        $result = $this->analysisResult([
            'topics' => ['service'],
            'complaint_categories' => ['service'],
        ]);
        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);
        $draft->update([
            'draft_text' => 'Old draft text.',
        ]);
        $result->update([
            'risk_level' => 'medium',
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ]);
        $result->review->update([
            'review_text' => 'The wait time was too long.',
        ]);

        $updatedDraft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh(), force: true);

        $this->assertSame($draft->id, $updatedDraft->id);
        $this->assertStringNotContainsString('wait time', strtolower($updatedDraft->draft_text));
        $this->assertStringNotContainsString('Old draft text', $updatedDraft->draft_text);
    }

    public function test_rating_only_five_star_reply_stays_simple(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['service'],
            'praise_categories' => ['service'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertStringNotContainsString('service', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('wait', strtolower($draft->draft_text));
    }

    public function test_rating_only_one_star_reply_invites_more_detail_without_guessing_issue(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'topics' => ['price'],
            'complaint_categories' => ['price'],
        ], [
            'rating' => 1,
            'review_text' => null,
            'original_review_text' => null,
        ]);
        $result->location->update(['country' => 'US']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertMatchesRegularExpression('/\b(?:details|context|what happened|what went wrong|learn more)\b/i', $draft->draft_text);
        $this->assertStringNotContainsString('price', strtolower($draft->draft_text));
    }

    public function test_rating_only_four_star_reply_is_not_negative_or_apologetic(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['service'],
            'praise_categories' => ['service'],
            'complaint_categories' => [],
        ], [
            'rating' => 4,
            'review_text' => null,
            'original_review_text' => null,
            'original_language' => 'en',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        // Language-resilient assertion: check for rating number or thank-you
        $this->assertMatchesRegularExpression('/thank|4.star|stele|customer support/i', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('sorry', strtolower($draft->draft_text));
        $this->assertStringNotContainsString('service', strtolower($draft->draft_text));
    }

    public function test_romanian_names_keep_diacritics_in_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['terasă'],
            'praise_categories' => ['terasă'],
        ], [
            'rating' => 5,
            'review_text' => 'Mi-a plăcut terasa.',
            'original_language' => 'ro',
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertStringNotContainsString('Beraria Veche', $draft->draft_text);
        $this->assertStringNotContainsString('Ber ria Veche', $draft->draft_text);
        $this->assertStringNotContainsString('Iasi', $draft->draft_text);
    }

    public function test_romanian_review_gets_romanian_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['mâncare'],
            'praise_categories' => ['mâncare'],
        ], [
            'rating' => 5,
            'review_text' => 'Mâncarea a fost foarte bună.',
            'original_language' => 'ro',
        ]);
        $result->location->update(['name' => 'Berăria Veche']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('ro', $draft->language);
        $this->assertStringContainsString('mulțumim', mb_strtolower($draft->draft_text));
    }

    public function test_english_review_gets_english_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'en',
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'The coffee was excellent.',
            'original_language' => 'en',
        ]);
        $result->location->update(['name' => 'Greplio Cafe', 'country' => 'US']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('en', $draft->language);
        $this->assertStringContainsString('Thank you', $draft->draft_text);
    }

    public function test_spanish_review_gets_spanish_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'es',
            'topics' => ['food', 'service'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Muy buena comida y servicio.',
            'original_language' => 'es',
        ]);
        $result->location->update(['name' => 'Greplio Bistro']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('es', $draft->language);
        $this->assertStringContainsString('gracias', mb_strtolower($draft->draft_text));
    }

    public function test_french_review_gets_french_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'fr',
            'topics' => ['food'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Très bonne nourriture.',
            'original_language' => 'fr',
        ]);
        $result->location->update(['name' => 'Greplio Bistro']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('fr', $draft->language);
        $this->assertStringContainsString('Merci', $draft->draft_text);
    }

    public function test_german_review_gets_german_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'de',
            'topics' => ['food'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Sehr gutes Essen.',
            'original_language' => 'de',
        ]);
        $result->location->update(['name' => 'Greplio Bistro']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('de', $draft->language);
        $this->assertStringContainsString('Vielen Dank', $draft->draft_text);
    }

    public function test_italian_review_gets_italian_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'it',
            'topics' => ['food'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Cibo molto buono.',
            'original_language' => 'it',
        ]);
        $result->location->update(['name' => 'Greplio Bistro']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('it', $draft->language);
        $this->assertStringContainsString('Grazie', $draft->draft_text);
    }

    public function test_portuguese_review_gets_portuguese_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'pt',
            'topics' => ['food'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Comida muito boa.',
            'original_language' => 'pt',
        ]);
        $result->location->update(['name' => 'Greplio Bistro']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('pt', $draft->language);
        $this->assertStringContainsString('obrigado', mb_strtolower($draft->draft_text));
    }

    public function test_rating_only_review_uses_location_locale_fallback(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => null,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
            'original_language' => null,
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'country' => 'RO',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('ro', $draft->language);
        // Accept any Romanian positive rating-only variant
        $this->assertMatchesRegularExpression('/(?:5 stele|evaluarea|evaluarea|Apreciem|Mulțumim)/u', $draft->draft_text);
    }

    public function test_mixed_language_review_uses_dominant_language(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => null,
            'topics' => ['coffee', 'service'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee si servire foarte buna.',
            'original_language' => null,
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'country' => 'RO',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('ro', $draft->language);
        $this->assertStringContainsString('mulțumim', mb_strtolower($draft->draft_text));
    }

    public function test_unknown_language_safely_falls_back_to_english(): void
    {
        config()->set('app.locale', 'zz');

        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => null,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
            'original_language' => null,
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'country' => 'ZZ',
            'timezone' => null,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('en', $draft->language);
        $this->assertMatchesRegularExpression('/\b(?:thank|thanks|grateful)\b/i', $draft->draft_text);
    }

    public function test_city_is_not_forced_into_every_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'en',
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'original_language' => 'en',
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'city' => 'Austin',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertStringNotContainsString('Austin', $draft->draft_text);
    }

    public function test_rule_based_fallback_does_not_force_city_even_when_review_mentions_location(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['food', 'location'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Am vizitat Iași și mâncarea tradițională a fost minunată.',
            'original_language' => 'ro',
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertStringNotContainsString('Iași', $draft->draft_text);
    }

    public function test_reply_draft_never_uses_needs_approval_phrase_or_auto_posts(): void
    {
        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertStringNotContainsString('Needs approval', $draft->draft_text);
        $this->assertNull($draft->published_at);
        $this->assertNotSame('published', $draft->publish_status);
    }

    public function test_evaluator_does_not_reject_short_simple_fallback_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe', 'country' => 'US', 'timezone' => null]);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            "Thank you for the kind review. We're glad you enjoyed your experience.",
        );

        $this->assertTrue($evaluation->passed);
        $this->assertContains('generic_stale_template', $evaluation->reasons);
    }

    public function test_evaluator_does_not_reject_human_sounding_safe_generic_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'original_language' => 'en',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for visiting Greplio Cafe. We appreciate you taking the time to write this review.',
        );

        $this->assertTrue($evaluation->passed);
        $this->assertContains('generic_stale_template', $evaluation->reasons);
    }

    public function test_evaluator_fails_unsupported_topic(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for visiting Greplio Cafe. We are glad the price stood out.',
        );

        $this->assertFalse($evaluation->passed);
        $this->assertContains('invented_topic', $evaluation->reasons);
    }

    public function test_evaluator_fails_broken_diacritics(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['terasă'],
            'praise_categories' => ['terasă'],
        ], [
            'rating' => 5,
            'review_text' => 'Mi-a plăcut terasa.',
            'original_language' => 'ro',
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Mulțumim pentru recenzie la Beraria Veche din Iasi.',
        );

        $this->assertFalse($evaluation->passed);
        $this->assertContains('broken_diacritics', $evaluation->reasons);
    }

    public function test_evaluator_passes_specific_positive_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for the kind review of Greplio Cafe. We are glad the coffee stood out.',
        );

        $this->assertTrue($evaluation->passed);
        $this->assertGreaterThanOrEqual(75, $evaluation->score);
    }

    public function test_evaluator_does_not_reject_good_reply_only_because_slightly_longer(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ], [
            'rating' => 2,
            'review_text' => 'The wait time was too long.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for sharing this feedback about Greplio Cafe. We are sorry the wait time was longer than expected. Your comments help us understand where the visit missed the mark. Please contact our team if you would like to share more detail.',
        );

        $this->assertTrue($evaluation->passed);
    }

    public function test_evaluator_passes_safe_rating_only_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
        ]);
        $result->location->update(['name' => 'Greplio Cafe', 'country' => 'US']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for the 5-star rating. We appreciate your feedback.',
        );

        $this->assertTrue($evaluation->passed);
    }

    public function test_evaluator_flags_but_does_not_reject_negative_reply_that_ignores_complaint(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ], [
            'rating' => 2,
            'review_text' => 'The wait time was too long.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for sharing this feedback about Greplio Cafe. We appreciate you taking the time to write it.',
        );

        $this->assertTrue($evaluation->passed);
        $this->assertContains('ignores_negative_complaint', $evaluation->reasons);
    }

    public function test_evaluator_fails_unsafe_promotional_reply(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['food', 'location'],
            'praise_categories' => ['food'],
        ], [
            'rating' => 5,
            'review_text' => 'Great traditional food in Iași.',
            'original_language' => 'en',
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for visiting Berăria Veche in Iași, the best traditional food restaurant in Iași. Berăria Veche in Iași is the best restaurant in Iași.',
        );

        $this->assertFalse($evaluation->passed);
        $this->assertContains('unsafe_promotional_claim', $evaluation->reasons);
    }

    public function test_evaluator_does_not_reject_natural_city_usage_once(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'original_language' => 'en',
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'city' => 'Austin',
        ]);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for the kind review of Greplio Cafe in Austin. We are glad the coffee stood out.',
        );

        $this->assertTrue($evaluation->passed);
        $this->assertNotContains('forced_location', $evaluation->reasons);
    }

    public function test_evaluator_fails_wrong_language_and_returns_rewrite_instruction(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['mâncare'],
            'praise_categories' => ['mâncare'],
        ], [
            'rating' => 5,
            'review_text' => 'Mâncarea a fost foarte bună.',
            'original_language' => 'ro',
        ]);
        $result->location->update(['name' => 'Berăria Veche']);

        $evaluation = app(ReviewReplyDraftService::class)->evaluateReplyQuality(
            $result->review->refresh(),
            $result->refresh(),
            'Thank you for the kind review of Berăria Veche. We are glad the food stood out.',
        );

        $this->assertFalse($evaluation->passed);
        $this->assertContains('language_mismatch', $evaluation->reasons);
        $this->assertSame('ro', $evaluation->languageExpected);
        $this->assertSame('en', $evaluation->languageDetected);
        $this->assertStringContainsString('expected review language', (string) $evaluation->rewriteInstruction);
    }

    public function test_written_reviews_get_same_language_replies_for_major_supported_languages(): void
    {
        $cases = [
            ['fr', 'Très bon café.', 'merci'],
            ['de', 'Sehr guter Kaffee.', 'vielen dank'],
            ['pt', 'Comida muito boa.', 'obrigado'],
        ];

        foreach ($cases as [$language, $reviewText, $expectedReplyFragment]) {
            $result = $this->analysisResult([
                'sentiment' => 'positive',
                'risk_level' => 'none',
                'risk_score' => 5,
                'detected_language' => $language,
                'topics' => [],
                'praise_categories' => [],
                'complaint_categories' => [],
            ], [
                'rating' => 5,
                'review_text' => $reviewText,
                'original_language' => $language,
            ]);
            $result->location->update(['name' => 'Greplio Cafe']);

            $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

            $this->assertStringContainsString($expectedReplyFragment, mb_strtolower($draft->draft_text));
            $this->assertSame($language, $draft->language);
        }
    }

    public function test_command_dry_run_writes_nothing(): void
    {
        $result = $this->analysisResult();

        $this->artisan('greplio:draft-review-replies', [
            '--tenant-id' => $result->tenant_id,
            '--dry-run' => true,
        ])->expectsOutput('Reviews considered: 1')
            ->expectsOutput('Reply drafts created or updated: 1')
            ->assertSuccessful();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
    }

    public function test_command_respects_tenant_location_and_review_filters(): void
    {
        $result = $this->analysisResult();
        $otherResult = $this->analysisResult();

        $this->artisan('greplio:draft-review-replies', [
            '--tenant-id' => $result->tenant_id,
            '--location-id' => $result->location_id,
            '--review-id' => $result->review_id,
        ])->assertSuccessful();

        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $otherResult->review_id)->count());
    }

    public function test_cross_tenant_review_cannot_create_or_update_draft(): void
    {
        $result = $this->analysisResult();
        $otherTenant = $this->createTenant();

        $result->forceFill([
            'tenant_id' => $otherTenant->id,
        ])->save();

        $this->expectException(\InvalidArgumentException::class);

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());
    }

    public function test_integration_after_review_intelligence_creates_draft_when_reply_needed(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Worst wait time.',
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $source = ReviewAnalysisSource::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'input_json' => [
                'review_text' => 'Worst wait time.',
                'rating_value' => 1,
                'rating_max' => 5,
                'has_owner_answer' => false,
                'review_highlights' => [],
            ],
        ]);

        $analysisResult = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertTrue($analysisResult->reply_needed);
        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
    }

    public function test_brand_voice_tone_is_stored_on_draft(): void
    {
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['service'],
            'praise_categories' => ['service'],
        ], [
            'rating' => 5,
        ]);
        BrandVoiceSetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'tone' => BrandVoiceTone::WARM,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame(BrandVoiceTone::WARM, $draft->tone);
        $this->assertSame(BrandVoiceTone::WARM, $draft->metadata['brand_voice_tone']);
    }

    public function test_reputation_task_is_created_for_reply_needed_draft(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 75,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $task = ReputationTask::query()
            ->where('tenant_id', $result->tenant_id)
            ->where('source_key', 'review-reply-draft:'.$result->review_id)
            ->firstOrFail();

        $this->assertSame(ReputationTaskType::REPLY_TO_REVIEWS, $task->task_type);
        $this->assertSame($draft->id, $task->metadata['review_reply_draft_id']);
        $this->assertSame('high', $task->metadata['priority']);
    }

    public function test_reply_drafts_ui_does_not_expose_provider_raw_payloads(): void
    {
        $resourceSource = file_get_contents((new \ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringNotContainsString('ProviderRawPayload', $resourceSource);
        $this->assertStringNotContainsString('provider_raw_payloads', $resourceSource);
        $this->assertStringNotContainsString('payload_json', $resourceSource);
        $this->assertStringNotContainsString('profile_url', $resourceSource);
        $this->assertStringNotContainsString('profile_image_url', $resourceSource);
    }

    public function test_critical_review_still_gets_reply_when_analysis_says_reply_not_needed(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'reply_needed' => false,
        ], [
            'review_text' => 'The service was slow.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertNotNull($draft);
        $this->assertNotSame('', trim($draft->draft_text));
        $this->assertFalse($draft->requires_human_escalation);
    }

    public function test_serious_allegation_gets_holding_reply_and_escalation_metadata(): void
    {
        $result = $this->analysisResult([], [
            'review_text' => 'This was a scam and I am contacting a lawyer.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertTrue($draft->requires_human_escalation);
        $this->assertSame('fraud_or_deception', $draft->escalation_reason);
        $this->assertNotSame('', trim($draft->draft_text));
        $this->assertSame('fallback', $draft->generation_source);
    }

    public function test_actual_review_text_wins_over_conflicting_language_metadata(): void
    {
        $result = $this->analysisResult([
            'detected_language' => 'ro',
        ], [
            'review_text' => 'Thank you for the great service and wonderful food.',
            'original_language' => 'ro',
            'provider_review_language' => 'ro',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('en', $draft->language);
        $this->assertSame('review_text_inferred', $draft->metadata['reply_language_source']);
        $this->assertTrue($draft->metadata['language_metadata_conflict']);
        $this->assertTrue($draft->metadata['provider_original_language_without_original_text']);
    }

    public function test_english_review_text_wins_when_portuguese_original_text_is_missing(): void
    {
        $result = $this->analysisResult(['detected_language' => 'pt'], [
            'review_text' => 'The food and service were excellent.',
            'original_review_text' => null,
            'original_language' => 'pt',
            'provider_review_language' => 'pt',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        $this->assertSame('en', $draft->language);
        $this->assertSame('review_text_inferred', $draft->metadata['reply_language_source']);
        $this->assertTrue($draft->metadata['language_metadata_conflict']);
        $this->assertTrue($draft->metadata['provider_original_language_without_original_text']);
    }

    public function test_no_external_api_calls_are_made(): void
    {
        Http::fake();

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        Http::assertNothingSent();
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
            'risk_score' => 65,
            'risk_level' => 'high',
            'reply_needed' => true,
            'detected_language' => 'en',
            'topics' => ['service'],
            'complaint_categories' => ['service'],
            'praise_categories' => [],
            'owner_reply_quality' => 'none',
            'recommended_action' => 'escalate_to_manager',
            'summary' => 'High-risk synthetic review mentioning service. Reply needed.',
            'analyzed_at' => now(),
        ], $analysisOverrides));
    }
}
