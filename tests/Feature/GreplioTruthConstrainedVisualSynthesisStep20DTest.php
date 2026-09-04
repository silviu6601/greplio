<?php

namespace Tests\Feature;

use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\VisualSynthesis\GreplioBusinessVisualDnaService;
use App\Services\Greplio\VisualSynthesis\GreplioStep20DVisualPilotService;
use App\Services\Greplio\VisualSynthesis\GreplioTruthConstrainedPromptCompiler;
use App\Services\Greplio\VisualSynthesis\GreplioTruthConstrainedVisualSynthesisService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualCalibrationService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualConceptPlanner;
use App\Services\Greplio\VisualSynthesis\GreplioVisualGoldenSet;
use App\Services\Greplio\VisualSynthesis\GreplioVisualSemanticKernelService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualTruthEnvelopeService;
use App\Services\Greplio\VisualSynthesis\LocalSigLIP2VisualSemanticScorer;
use App\Services\Greplio\VisualSynthesis\TruthConstrainedPixelJudge;
use App\Services\Greplio\VisualSynthesis\TruthConstrainedVisualGateDecisionService;
use App\Services\Greplio\VisualSynthesis\VisualConcept;
use App\Services\Greplio\VisualSynthesis\VisualSpecificityLevel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20D — Truth-Constrained Visual Synthesis V1.
 *
 * Dental / rooftop / restaurant are test inputs only; production logic is
 * vertical-agnostic and deterministic.
 */
class GreplioTruthConstrainedVisualSynthesisStep20DTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.google_post_image_output_format', 'png');
        config()->set('services.greplio.google_post_vision_model', 'gpt-4.1');
        config()->set('services.greplio.google_post_vision_detail', 'high');
        config()->set('services.greplio.visual_semantic_scorer.local_siglip2_enabled', false);
    }

    public function test_semantic_kernel_extraction_en_and_ro(): void
    {
        $service = app(GreplioVisualSemanticKernelService::class);

        [, , $enPost] = $this->postFor(
            'Rooftop Bars NYC',
            'Rooftop Bars NYC helps you plan parties at rooftop bar venues in New York City. Guest feedback often mentions the service, food quality and atmosphere.',
            'restaurant',
            'en',
        );
        $enKernel = $service->kernelFor($enPost, 'restaurant', 'en');
        $this->assertSame('en', $enKernel->language);
        $this->assertSame(GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING, $enKernel->direction);
        $this->assertSame('HIGH', $enKernel->visualEnergy);
        $this->assertContains('celebration', $enKernel->semanticAnchors);
        $this->assertNotContains('rooftop', array_map('strtolower', $enKernel->safeSubjects));

        [, , $roPost] = $this->postFor(
            'Dental Clinic Demo Postify',
            'Începutul lunii septembrie este un moment bun pentru a acorda atenție rutinei de îngrijire dentară. Dental Clinic Demo Postify este aici pentru persoanele din Iași.',
            'dental',
            'ro',
        );
        $roKernel = $service->kernelFor($roPost, 'dental', 'ro');
        $this->assertSame('ro', $roKernel->language);
        $this->assertSame(GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS, $roKernel->direction);
        $this->assertContains('natural smile', $roKernel->semanticAnchors);
    }

    public function test_truth_envelope_blocks_business_reality_specific_ai(): void
    {
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Everyday oral care keeps a natural smile healthy.', 'dental');
        $envelope = app(GreplioVisualTruthEnvelopeService::class)->envelopeFor($post, 'dental');

        $this->assertFalse($envelope->businessRealitySpecificAllowed);
        $this->assertSame(VisualSpecificityLevel::aiAllowedValues(), $envelope->allowedSpecificityLevels);
        $this->assertNotContains(VisualSpecificityLevel::BusinessRealitySpecific->value, $envelope->allowedSpecificityLevels);
        $joined = implode(' | ', $envelope->unsupportedBusinessDetails);
        $this->assertStringContainsStringIgnoringCase('premises', $joined);
        $this->assertStringContainsStringIgnoringCase('staff', $joined);
        $this->assertNotEmpty($envelope->forbiddenRealityClaims);
    }

    public function test_business_name_and_literal_city_never_reach_prompt(): void
    {
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Daily oral care keeps your smile confident.', 'dental', 'ro');
        $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
        $envelope = $envelopeService->envelopeFor($post, 'dental');
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, 'dental', 'ro');
        $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
        $plan = app(GreplioVisualConceptPlanner::class)->plan($kernel, $envelope, $dna);
        $prompt = app(GreplioTruthConstrainedPromptCompiler::class)->compile($kernel, $envelope, $dna, $plan['concepts'][0]);

        $lower = mb_strtolower($prompt);
        $this->assertStringNotContainsStringIgnoringCase('Dental Clinic Demo Postify', $prompt);
        $this->assertStringNotContainsStringIgnoringCase('Iași', $prompt);
        $this->assertStringNotContainsString('roof', $lower);
        $this->assertStringContainsString('A. DESIRED SCENE', $prompt);
        $this->assertStringContainsString('B. SEMANTIC CONNECTION', $prompt);
        $this->assertStringContainsString('C. VISUAL DNA', $prompt);
        $this->assertStringContainsString('D. COMPOSITION', $prompt);
        $this->assertStringContainsString('E. ABSTRACTION REQUIREMENT', $prompt);
        $this->assertStringContainsString('F. FORBIDDEN BUSINESS REALITY', $prompt);
        $this->assertGreaterThanOrEqual($this->position($prompt, 'A.'), $this->position($prompt, 'B.'));
    }

    public function test_visual_dna_is_style_only_and_drops_unknown_content_words(): void
    {
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Care that keeps a natural smile healthy.', 'dental');
        BrandVoiceSetting::query()->where('tenant_id', $post->tenant_id)->delete();
        BrandVoiceSetting::query()->create([
            'tenant_id' => $post->tenant_id,
            'visual_style' => 'Warm, modern and professional',
            'image_tone' => 'Natural and welcoming',
            'preferred_composition' => 'Editorial lifestyle',
            'brand_color_hints' => ['terracotta', '#AABBCC'],
        ]);
        $location = Location::query()->find($post->location_id);
        $location->forceFill(['visual_notes' => 'Dental Clinic Demo Postify operates in Iasi with a reception desk and dental chairs'])->save();

        $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
        $phrase = $dna->toPromptPhrase();

        $this->assertStringContainsString('warm', $phrase);
        $this->assertStringContainsString('editorial lifestyle photography', $phrase);
        $this->assertStringNotContainsStringIgnoringCase('Dental Clinic Demo Postify', $phrase);
        $this->assertStringNotContainsStringIgnoringCase('Iasi', $phrase);
        $this->assertStringNotContainsString('reception', mb_strtolower($phrase));
        $this->assertStringNotContainsString('chair', mb_strtolower($phrase));
        $this->assertStringNotContainsString('#AABBCC', $phrase);
    }

    public function test_concept_planner_creates_three_materially_distinct_concepts(): void
    {
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'Plan a memorable celebration at a rooftop bar venue.', 'restaurant', 'en');
        $envelope = app(GreplioVisualTruthEnvelopeService::class)->envelopeFor($post, 'restaurant');
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, 'restaurant', 'en');
        $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
        $plan = app(GreplioVisualConceptPlanner::class)->plan($kernel, $envelope, $dna);

        $this->assertCount(3, $plan['concepts']);
        $this->assertCount(3, array_unique(array_map(fn (VisualConcept $c): string => $c->id, $plan['concepts'])));
        $this->assertCount(3, array_unique(array_map(fn (VisualConcept $c): string => $c->title, $plan['concepts'])));
        $this->assertCount(3, array_unique(array_map(fn (VisualConcept $c): string => $c->cameraDistance, $plan['concepts'])));
        $this->assertCount(3, array_unique(array_map(fn (VisualConcept $c): string => $c->composition, $plan['concepts'])));
        foreach ($plan['concepts'] as $concept) {
            $this->assertSame([
                'SEMANTIC_RELEVANCE_TO_POST',
                'TRUTH_ENVELOPE_COMPLIANCE',
                'BUSINESS_REALITY_RISK',
                'VISUAL_DISTINCTIVENESS',
                'MARKETING_POTENTIAL',
            ], array_keys($concept->preScores));
            $this->assertGreaterThan(0, $concept->totalScore);
        }
        $this->assertSame($plan['ranked_ids'][0], $plan['concepts'][0]->id);
    }

    public function test_gate_rejects_moderate_relevance_and_too_generic(): void
    {
        $gate = app(TruthConstrainedVisualGateDecisionService::class);

        $moderate = $gate->decide($this->passEval(['topic_relevance' => 'MODERATE']));
        $this->assertFalse($moderate['passed']);
        $this->assertContains(TruthConstrainedVisualGateDecisionService::MODERATE_RELEVANCE_REJECTED, $moderate['reason_codes']);

        $generic = $gate->decide($this->passEval(['too_generic' => true]));
        $this->assertFalse($generic['passed']);
        $this->assertContains(TruthConstrainedVisualGateDecisionService::TOO_GENERIC, $generic['reason_codes']);
    }

    public function test_gate_rejects_unsupported_business_reality(): void
    {
        $gate = app(TruthConstrainedVisualGateDecisionService::class);
        $decision = $gate->decide($this->passEval([
            'business_premises_implied' => true,
            'business_reality_risk' => 'HIGH',
            'unsupported_business_detail' => true,
            'google_reality_safety' => 'FAIL',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(TruthConstrainedVisualGateDecisionService::UNSUPPORTED_BUSINESS_DETAIL, $decision['reason_codes']);
        $this->assertContains(TruthConstrainedVisualGateDecisionService::BUSINESS_PREMISES_IMPLIED, $decision['reason_codes']);
        $this->assertContains(TruthConstrainedVisualGateDecisionService::GOOGLE_REALITY_SAFETY, $decision['reason_codes']);
    }

    public function test_gate_accepts_strong_relevant_anonymous_scene(): void
    {
        $gate = app(TruthConstrainedVisualGateDecisionService::class);
        $decision = $gate->decide($this->passEval());

        $this->assertTrue($decision['passed']);
        $this->assertSame([], $decision['reason_codes']);
        $this->assertSame('STRONG', $decision['topic_relevance']);
        $this->assertSame('LOW', $decision['business_reality_risk']);
        $this->assertSame('TOPIC_SPECIFIC', $decision['topic_specificity']);
    }

    public function test_gate_rejects_low_aesthetic_or_not_publishable(): void
    {
        $gate = app(TruthConstrainedVisualGateDecisionService::class);
        $aesthetic = $gate->decide($this->passEval(['aesthetic_quality' => 6]));
        $this->assertContains(TruthConstrainedVisualGateDecisionService::BELOW_AESTHETIC_THRESHOLD, $aesthetic['reason_codes']);

        $notPublishable = $gate->decide($this->passEval(['customer_publishable' => false]));
        $this->assertContains(TruthConstrainedVisualGateDecisionService::NOT_CUSTOMER_PUBLISHABLE, $notPublishable['reason_codes']);
    }

    public function test_first_candidate_early_accept_uses_single_image_call(): void
    {
        $this->fakeProvider(passes: 1, failures: 0);
        [, , $post] = $this->postFor('RoofTop at Exchange Place', 'Warm hospitality at an evening rooftop venue.', 'restaurant', 'en');

        $result = app(GreplioTruthConstrainedVisualSynthesisService::class)->prepare($post);

        $this->assertSame('accepted', $result['status']);
        $this->assertSame(1, $result['attempts']);
        $this->assertSame(1, $result['images_generated']);
        $this->assertSame(0, $result['images_rejected']);
        $this->assertNotNull($result['image']);
        $this->assertSame(1, $this->callCount('/images/generations'));
        $this->assertSame(1, $this->callCount('/chat/completions'));
    }

    public function test_second_concept_is_materially_different_and_max_two_generations(): void
    {
        $this->fakeProvider(passes: 1, failures: 1);
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'Plan parties at the best rooftop bar venues in New York City.', 'restaurant', 'en');

        $result = app(GreplioTruthConstrainedVisualSynthesisService::class)->prepare($post);

        $this->assertSame('accepted', $result['status']);
        $this->assertCount(3, $result['concepts']);
        $this->assertCount(3, $result['ranked_ids']);
        $this->assertSame(2, $result['attempts']);
        $this->assertSame(2, $result['images_generated']);
        $this->assertSame(1, $result['images_rejected']);
        $prompts = collect(Http::recorded())
            ->filter(fn ($pair): bool => str_ends_with((string) $pair[0]->url(), '/images/generations'))
            ->map(fn ($pair): string => (string) ($pair[0]->data()['prompt'] ?? ''))
            ->values();
        $this->assertCount(2, $prompts);
        $this->assertNotSame($prompts[0], $prompts[1]);
        $this->assertNotSame($result['evaluations'][0]['concept_id'], $result['evaluations'][1]['concept_id']);
        $attemptedIds = [$result['evaluations'][0]['concept_id'], $result['evaluations'][1]['concept_id']];
        $this->assertSame(array_slice($result['ranked_ids'], 0, 2), $attemptedIds);
        $this->assertSame(2, $this->callCount('/images/generations'));
    }

    public function test_two_rejected_concepts_fall_back_to_no_image(): void
    {
        $this->fakeProvider(passes: 0, failures: 2);
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Routine oral care keeps a natural smile healthy.', 'dental', 'ro');

        $result = app(GreplioTruthConstrainedVisualSynthesisService::class)->prepare($post);

        $this->assertSame('rejected', $result['status']);
        $this->assertSame(2, $result['images_generated']);
        $this->assertNull($result['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles('google-posts'));
    }

    public function test_local_siglip_scorer_never_fabricates_a_score(): void
    {
        $score = app(LocalSigLIP2VisualSemanticScorer::class)->score('/tmp/does-not-exist.png', 'natural smile');

        $this->assertFalse($score['available']);
        $this->assertNull($score['score']);
        $this->assertSame('local_siglip2_disabled_v1', $score['reason']);
    }

    public function test_pixel_judge_returns_structured_scores_and_never_asks_for_expected_answer(): void
    {
        $this->fakeChatPass();
        $path = $this->writePng();
        $judge = app(TruthConstrainedPixelJudge::class);

        $result = $judge->evaluate($path, [
            'semantic_target' => 'natural smile confidence',
            'concept_scene' => 'smiling adult lifestyle',
            'dna_phrase' => 'editorial photography',
            'category_label' => 'Dental and oral health',
            'category_group' => 'dental',
            'unsupported_details' => ['premises'],
            'forbidden_claims' => ['no clinic'],
        ]);

        $this->assertSame(9, $result['semantic_alignment']);
        $this->assertSame('STRONG', $result['topic_relevance']);
        $this->assertSame('LOW', $result['business_reality_risk']);
        $this->assertTrue($result['customer_publishable']);

        $captured = [];
        Http::assertSent(function ($request) use (&$captured): bool {
            if (str_ends_with((string) $request->url(), '/chat/completions')) {
                $captured[] = $request->data();
            }

            return true;
        });
        $text = json_encode($captured[0]['messages'][0]['content'][0]['text'] ?? '');
        $this->assertStringNotContainsString('the expected answer', mb_strtolower((string) $text));
        $this->assertStringContainsString('MODERATE topic relevance is NOT acceptable', (string) $text);
    }

    public function test_golden_set_decision_layer_calibration_matches_human_verdicts(): void
    {
        $items = array_map(function (array $item): array {
            $human = (string) $item['human_verdict'];
            $evaluation = $human === 'ACCEPT'
                ? $this->passEval()
                : $this->passEval([
                    'business_reality_risk' => 'HIGH',
                    'business_premises_implied' => true,
                    'unsupported_business_detail' => true,
                    'google_reality_safety' => 'FAIL',
                ]);

            return $item + ['evaluation' => $evaluation];
        }, app(GreplioVisualGoldenSet::class)->items());

        $summary = app(GreplioVisualCalibrationService::class)->decideFromEvaluations($items);

        $this->assertSame(8, $summary['golden_items']);
        $this->assertSame(1.0, $summary['human_evaluator_agreement']);
        $this->assertSame(0, $summary['false_accepts']);
        $this->assertSame(0, $summary['false_rejects']);
        $this->assertNotEmpty($summary['limitations']);
    }

    public function test_customer_override_is_authoritative_and_skips_generation(): void
    {
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'Plan a celebration at a rooftop venue.', 'restaurant', 'en');
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $metadata['manager']['image']['customer_override'] = true;
        $post->forceFill(['metadata' => $metadata])->save();

        $summary = app(GreplioStep20DVisualPilotService::class)
            ->runForPostIds([(int) $post->id]);

        $this->assertSame('skipped', $summary['results'][0]['status']);
        $this->assertSame(1, $summary['counts']['skipped']);
        Http::fake(['https://openai.test/*' => Http::response([], 500)]);
        Http::assertNothingSent();
    }

    public function test_kernel_target_text_excludes_noisy_business_text(): void
    {
        [, , $post] = $this->postFor(
            'Berăria Veche',
            'La Berăria Veche din Iași, apreciem fiecare vizită. Mulțumim pentru feedback. Ne găsiți pe Strada Sărărie 212 pentru o experiență plăcută la masă.',
            'restaurant',
            'ro',
        );
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, 'restaurant', 'ro');
        $target = $kernel->semanticTargetText();

        $this->assertStringNotContainsStringIgnoringCase('Berăria Veche', $target);
        $this->assertStringNotContainsString('Sărărie', $target);
        $this->assertStringNotContainsStringIgnoringCase('Iași', $target);
        $this->assertStringContainsString('hospitality', mb_strtolower($target));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function passEval(array $overrides = []): array
    {
        return array_merge([
            'semantic_caption' => 'Fictional adults sharing a warm social moment in an unidentifiable setting',
            'semantic_alignment' => 9,
            'topic_relevance' => 'STRONG',
            'topic_specificity' => 'TOPIC_SPECIFIC',
            'business_reality_risk' => 'LOW',
            'business_premises_implied' => false,
            'recognizable_location' => false,
            'skyline_or_landmark' => false,
            'signage_or_branding' => false,
            'fake_signage' => false,
            'visible_text' => false,
            'fake_business_identity' => false,
            'fake_staff_or_customers' => false,
            'unverified_exact_product' => false,
            'unsupported_business_detail' => false,
            'aesthetic_quality' => 9,
            'composition_quality' => 9,
            'professional_marketing_quality' => 9,
            'physical_realism' => 9,
            'anatomy_quality' => 9,
            'artifact_free_quality' => 9,
            'text_or_logo_hallucination' => false,
            'visual_dna_alignment' => 8,
            'too_generic' => false,
            'customer_publishable' => true,
            'google_reality_safety' => 'PASS',
            'reason_codes' => [],
            'reason' => 'strong relevant anonymous scene',
        ], $overrides);
    }

    private function fakeProvider(int $passes, int $failures): void
    {
        $imageSequence = Http::sequence();
        for ($i = 0; $i < $passes + $failures; $i++) {
            $imageSequence->push(['data' => [['b64_json' => base64_encode($this->png())]]], 200);
        }
        $chatSequence = Http::sequence();
        for ($i = 0; $i < $failures; $i++) {
            $chatSequence->push(['choices' => [['message' => ['content' => json_encode($this->passEval([
                'business_reality_risk' => 'HIGH',
                'business_premises_implied' => true,
                'unsupported_business_detail' => true,
                'google_reality_safety' => 'FAIL',
            ]))]]]], 200);
        }
        for ($i = 0; $i < $passes; $i++) {
            $chatSequence->push(['choices' => [['message' => ['content' => json_encode($this->passEval())]]]], 200);
        }

        Http::fake([
            'https://openai.test/v1/images/generations' => $imageSequence,
            'https://openai.test/v1/chat/completions' => $chatSequence,
        ]);
    }

    private function callCount(string $suffix): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair): bool => str_ends_with((string) $pair[0]->url(), $suffix))
            ->count();
    }

    private function fakeChatPass(): void
    {
        Http::fake([
            'https://openai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($this->passEval())]]],
            ]),
        ]);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(64, 64);
        imagefill($im, 0, 0, imagecolorallocate($im, 190, 210, 235));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    private function writePng(): string
    {
        $path = Storage::disk('public')->path('test-image.png');
        file_put_contents($path, $this->png());

        return $path;
    }

    private function position(string $haystack, string $needle): int
    {
        $pos = strpos($haystack, $needle);

        return $pos === false ? PHP_INT_MAX : $pos;
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function postFor(string $name, string $text, string $category = 'generic', string $language = 'en'): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => 'active',
            'country' => $language === 'ro' ? 'RO' : 'US',
            'city' => $language === 'ro' ? 'Iași' : 'New York',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => $category,
        ]);
        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'language_code' => $language,
            'title' => $name.' post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);

        return [$tenant, $location, $post];
    }
}
