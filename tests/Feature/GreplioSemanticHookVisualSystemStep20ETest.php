<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\VisualSynthesis\BlindPostImageMatchingService;
use App\Services\Greplio\VisualSynthesis\GreplioBusinessVisualDnaService;
use App\Services\Greplio\VisualSynthesis\GreplioSemanticHookVisualSynthesisService;
use App\Services\Greplio\VisualSynthesis\GreplioStep20EVisualPilotService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualConceptPlanner;
use App\Services\Greplio\VisualSynthesis\GreplioVisualRepresentationModeService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualSemanticHookService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualSemanticKernelService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualTruthEnvelopeService;
use App\Services\Greplio\VisualSynthesis\PairwiseImageRankingService;
use App\Services\Greplio\VisualSynthesis\SemanticHookPixelJudge;
use App\Services\Greplio\VisualSynthesis\SemanticHookVisualGateDecisionService;
use App\Services\Greplio\VisualSynthesis\VisualConcept;
use App\Services\Greplio\VisualSynthesis\VisualRepresentationMode;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20E — Semantic-Hook Visual System V1.
 *
 * Post/location names and categories are test inputs only; production logic
 * is deterministic and vertical-agnostic.
 */
class GreplioSemanticHookVisualSystemStep20ETest extends FeatureTest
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
    }

    public function test_semantic_hook_is_visual_and_rejects_adjective_only(): void
    {
        $service = app(GreplioVisualSemanticHookService::class);
        $this->assertFalse($service->isVisualHook('professional, friendly, premium and warm'));
        $this->assertTrue($service->isVisualHook('hands arranging an event table with place settings and festive lighting'));
        $this->assertTrue($service->isVisualHook('morning brushing routine with a toothbrush and water at a home sink'));
    }

    public function test_hooks_are_post_specific_across_pilot_posts(): void
    {
        $hookService = app(GreplioVisualSemanticHookService::class);
        $kernelService = app(GreplioVisualSemanticKernelService::class);
        $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
        $hooks = [];

        foreach ([
            ['Rooftop Bars NYC', 'Plan parties and celebrations at rooftop bar venues.', 'restaurant', 'en', 'celebration'],
            ['Berăria Veche', 'Apreciem serviciul, atmosfera și fiecare vizită la masă.', 'restaurant', 'ro', 'hospitality'],
            ['La Umbreluțe', 'Bine ați venit la noul nostru profil pe Google.', 'bar', 'ro', 'welcome'],
            ['RoofTop at Exchange Place', 'Hospitality with American fare, cocktails and skyline views.', 'restaurant', 'en', 'dining'],
            ['Dental Clinic Demo Postify', 'Îngrijirea dentară zilnică menține un zâmbet sănătos.', 'dental', 'ro', 'dental'],
        ] as [$name, $text, $category, $language, $expected]) {
            [, , $post] = $this->postFor($name, $text, $category, $language);
            $envelope = $envelopeService->envelopeFor($post, $category);
            $resolved = $envelopeService->resolveCategory($post);
            $kernel = $kernelService->kernelFor($post, $resolved['group'], $language);
            $hook = $hookService->hookFor($kernel, $envelope);
            $this->assertTrue($hookService->isVisualHook($hook->primaryHook), $hook->primaryHook);
            $this->assertNotEmpty($hook->mustBeVisible);
            $hooks[$expected] = $hook->primaryHook;
        }

        $this->assertGreaterThanOrEqual(4, count(array_unique($hooks)));
    }

    public function test_romanian_care_word_never_routes_to_oral_wellness(): void
    {
        [, , $post] = $this->postFor(
            'La Umbreluțe',
            'Atmosfera, echipa și serviciul sunt în centrul experienței pe care o oferim zilnic. Mulțumim pentru feedback.',
            'restaurant',
            'ro',
        );
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, 'restaurant', 'ro');

        $this->assertSame(GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL, $kernel->direction);
        $this->assertNotSame(GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS, $kernel->direction);
    }

    public function test_english_service_copy_with_care_substrings_is_not_misrouted(): void
    {
        [, , $post] = $this->postFor(
            'RoofTop at Exchange Place',
            'Guests often share feedback about service and booking. Current visit and booking information is kept on this profile.',
            'restaurant',
            'en',
        );
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, 'restaurant', 'en');

        $this->assertSame(GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL, $kernel->direction);
        $this->assertNotSame(GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS, $kernel->direction);
    }

    public function test_representation_mode_planning_matches_reality_risk(): void
    {
        [, , $dental] = $this->postFor('Dental Clinic Demo Postify', 'Routine oral care keeps a natural smile healthy.', 'dental', 'ro');
        $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
        $kernelService = app(GreplioVisualSemanticKernelService::class);
        $hookService = app(GreplioVisualSemanticHookService::class);
        $modeService = app(GreplioVisualRepresentationModeService::class);

        $dentalEnvelope = $envelopeService->envelopeFor($dental, 'dental');
        $dentalKernel = $kernelService->kernelFor($dental, 'dental', 'ro');
        $dentalHook = $hookService->hookFor($dentalKernel, $dentalEnvelope);
        $dentalPlan = $modeService->planFor($dentalKernel, $dentalEnvelope, $dentalHook);
        $this->assertSame(VisualRepresentationMode::PhotorealEditorial, $dentalPlan['preferred']);
        $this->assertTrue($dentalPlan['photorealAllowed']);

        [, , $welcome] = $this->postFor('La Umbreluțe', 'Bine ați venit pe profilul nostru Google.', 'bar', 'ro');
        $welcomeEnvelope = $envelopeService->envelopeFor($welcome, 'bar');
        $welcomeKernel = $kernelService->kernelFor($welcome, 'restaurant', 'ro');
        $welcomeHook = $hookService->hookFor($welcomeKernel, $welcomeEnvelope);
        $welcomePlan = $modeService->planFor($welcomeKernel, $welcomeEnvelope, $welcomeHook);
        $this->assertSame(VisualRepresentationMode::EditorialIllustration, $welcomePlan['preferred']);
        $this->assertFalse($welcomePlan['photorealAllowed']);

        [, , $party] = $this->postFor('Rooftop Bars NYC', 'Plan memorable parties at rooftop venues.', 'restaurant', 'en');
        $partyEnvelope = $envelopeService->envelopeFor($party, 'restaurant');
        $partyKernel = $kernelService->kernelFor($party, 'restaurant', 'en');
        $partyHook = $hookService->hookFor($partyKernel, $partyEnvelope);
        $partyPlan = $modeService->planFor($partyKernel, $partyEnvelope, $partyHook);
        $this->assertSame(VisualRepresentationMode::MacroDetail, $partyPlan['preferred']);
    }

    public function test_three_concepts_use_three_different_modes_and_pass_diversity_gate(): void
    {
        foreach ([
            ['Rooftop Bars NYC', 'Plan memorable rooftop celebrations with us.', 'restaurant', 'en'],
            ['Berăria Veche', 'Apreciem atmosfera și serviciul la masă.', 'restaurant', 'ro'],
            ['Dental Clinic Demo Postify', 'Rutina zilnică de îngrijire dentară contează.', 'dental', 'ro'],
            ['La Umbreluțe', 'Bine ați venit la profilul nostru Google.', 'bar', 'ro'],
        ] as [$name, $text, $category, $language]) {
            [, , $post] = $this->postFor($name, $text, $category, $language);
            $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
            $envelope = $envelopeService->envelopeFor($post, $category);
            $resolved = $envelopeService->resolveCategory($post);
            $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, $resolved['group'], $language);
            $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
            $plan = app(GreplioVisualConceptPlanner::class)->plan($kernel, $envelope, $dna);
            $modes = array_values(array_unique(array_map(fn (VisualConcept $c): string => $c->representationMode?->value ?? '', $plan['concepts'])));
            $this->assertCount(3, $modes, $name);
            $this->assertTrue($plan['diversity']['pass'], $name.' '.implode(';', $plan['diversity']['reasons']));
            $this->assertCount(3, array_unique(array_map(fn (VisualConcept $c): string => (string) $c->uniqueVisualIdea, $plan['concepts'])), $name);
            $this->assertNotEmpty(array_filter($plan['concepts'], fn (VisualConcept $c): bool => ! $c->peoplePresent), $name.' people must not be the only solution');
        }
    }

    public function test_generic_smiling_person_and_diners_are_rejected(): void
    {
        $planner = app(GreplioVisualConceptPlanner::class);
        $this->assertTrue($planner->isGenericConcept(
            'a smiling woman in warm light',
            'smiling at the camera',
            'warm, friendly and professional',
        ));
        $this->assertTrue($planner->isGenericConcept(
            'friends around a table',
            'eating and chatting',
            'social and welcoming',
        ));
        $this->assertFalse($planner->isGenericConcept(
            'hands setting an elegant event table with place settings',
            'arranging celebration details',
            'hands arranging event place settings and festive decor',
        ));
    }

    public function test_gate_requires_hook_anchors_and_rejects_stock_cliches(): void
    {
        $gate = app(SemanticHookVisualGateDecisionService::class);
        $weak = $gate->decide($this->passEval([
            'semantic_hook_visible' => 'NO',
            'semantic_anchor_coverage' => 'WEAK',
            'stock_photo_cliche' => 'YES',
        ]));
        $this->assertFalse($weak['passed']);
        $this->assertContains(SemanticHookVisualGateDecisionService::HOOK_NOT_VISIBLE, $weak['reason_codes']);
        $this->assertContains(SemanticHookVisualGateDecisionService::ANCHOR_COVERAGE_WEAK, $weak['reason_codes']);
        $this->assertContains(SemanticHookVisualGateDecisionService::STOCK_PHOTO_CLICHE, $weak['reason_codes']);

        $interchangeable = $gate->decide($this->passEval(['interchangeability_for_this_post' => 'HIGH']));
        $this->assertContains(SemanticHookVisualGateDecisionService::INTERCHANGEABLE, $interchangeable['reason_codes']);

        $moderate = $gate->decide($this->passEval(['topic_relevance' => 'MODERATE']));
        $this->assertContains(SemanticHookVisualGateDecisionService::MODERATE_RELEVANCE_REJECTED, $moderate['reason_codes']);
    }

    public function test_gate_accepts_only_strong_evidence_backed_image(): void
    {
        $gate = app(SemanticHookVisualGateDecisionService::class);
        $pass = $gate->decide($this->passEval());
        $this->assertTrue($pass['passed']);
        $this->assertSame([], $pass['reason_codes']);
        $this->assertSame('STRONG', $pass['semantic_anchor_coverage']);
        $this->assertTrue($pass['semantic_hook_visible']);

        $notPublishable = $gate->decide($this->passEval(['customer_publishable' => 'NO']));
        $this->assertContains(SemanticHookVisualGateDecisionService::NOT_CUSTOMER_PUBLISHABLE, $notPublishable['reason_codes']);
    }

    public function test_judge_prompt_requires_visible_evidence_and_hook(): void
    {
        $this->fakeChatPass();
        $path = Storage::disk('public')->path('test.png');
        file_put_contents($path, $this->png());

        app(SemanticHookPixelJudge::class)->evaluate($path, [
            'semantic_target' => 'celebration planning',
            'visual_hook' => 'hands arranging event place settings',
            'unique_visual_idea' => 'hands arranging an elegant event table',
            'must_be_visible' => ['hands arranging decor'],
            'must_not_dominate' => ['alcohol product'],
            'representation_mode' => 'macro detail',
            'dna_phrase' => 'editorial photography',
            'category_label' => 'General',
            'category_group' => 'restaurant',
            'unsupported_details' => ['premises'],
        ]);

        $captured = [];
        Http::assertSent(function ($request) use (&$captured): bool {
            if (str_ends_with((string) $request->url(), '/chat/completions')) {
                $captured[] = $request->data();
            }

            return true;
        });
        $text = (string) ($captured[0]['messages'][0]['content'][0]['text'] ?? '');
        $this->assertStringContainsString('visible_evidence', $text);
        $this->assertStringContainsString('semantic_anchor_coverage', $text);
        $this->assertStringContainsString('stock_photo_cliche', $text);
        $this->assertStringContainsString('interchangeability_for_this_post', $text);
        $this->assertStringNotContainsString('the expected answer', mb_strtolower($text));
    }

    public function test_synthesis_early_accepts_on_first_semantic_hook_pass(): void
    {
        $this->fakeProvider(passes: 1, failures: 0);
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'Plan memorable rooftop celebrations with us.', 'restaurant', 'en');

        $result = app(GreplioSemanticHookVisualSynthesisService::class)->prepare($post);

        $this->assertSame('accepted', $result['status']);
        $this->assertSame(1, $result['attempts']);
        $this->assertSame(1, $result['images_generated']);
        $this->assertNotNull($result['unique_visual_idea']);
        $this->assertNotNull($result['representation_mode']);
        $this->assertSame('PASS', data_get($result, 'gate.passed') ? 'PASS' : 'FAIL');
        $this->assertSame(1, $this->callCount('/images/generations'));
    }

    public function test_synthesis_uses_materially_different_second_concept_and_max_two_generations(): void
    {
        $this->fakeProvider(passes: 1, failures: 1);
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Rutina zilnică de îngrijire dentară contează.', 'dental', 'ro');

        $result = app(GreplioSemanticHookVisualSynthesisService::class)->prepare($post);

        $this->assertSame('accepted', $result['status']);
        $this->assertSame(2, $result['attempts']);
        $this->assertSame(2, $result['images_generated']);
        $this->assertNotSame($result['evaluations'][0]['concept_id'], $result['evaluations'][1]['concept_id']);
        $this->assertNotSame($result['evaluations'][0]['representation_mode'], $result['evaluations'][1]['representation_mode']);
        $this->assertSame(2, $this->callCount('/images/generations'));
    }

    public function test_two_rejected_concepts_leave_no_image(): void
    {
        $this->fakeProvider(passes: 0, failures: 2);
        [, , $post] = $this->postFor('La Umbreluțe', 'Bine ați venit la profilul nostru Google.', 'bar', 'ro');

        $result = app(GreplioSemanticHookVisualSynthesisService::class)->prepare($post);

        $this->assertSame('rejected', $result['status']);
        $this->assertNull($result['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles('google-posts'));
    }

    public function test_blind_matching_reports_accuracy_and_confusion_matrix(): void
    {
        $service = new class extends BlindPostImageMatchingService
        {
            protected function shuffleLabels(array $postIds): array
            {
                return [4207, 4208, 4209, 4210, 4211];
            }
        };
        $paths = [];
        for ($i = 0; $i < 5; $i++) {
            $paths[] = Storage::disk('public')->path("img{$i}.png");
            file_put_contents($paths[$i], $this->png());
        }
        $imagePaths = [4207 => $paths[0], 4208 => $paths[1], 4209 => $paths[2], 4210 => $paths[3], 4211 => $paths[4]];
        $posts = array_map(fn (int $id): array => ['post_id' => $id, 'semantic_target' => 'target for '.$id, 'label' => 'post '.$id], [4207, 4208, 4209, 4210, 4211]);
        Http::fake([
            'https://openai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'matches' => [
                        'IMAGE_A' => ['predicted_post_id' => 4207, 'confidence' => 'HIGH', 'evidence' => ['planning decor']],
                        'IMAGE_B' => ['predicted_post_id' => 4208, 'confidence' => 'HIGH', 'evidence' => ['open welcome']],
                        'IMAGE_C' => ['predicted_post_id' => 4209, 'confidence' => 'HIGH', 'evidence' => ['shared meal']],
                        'IMAGE_D' => ['predicted_post_id' => 4210, 'confidence' => 'HIGH', 'evidence' => ['toothbrush']],
                        'IMAGE_E' => ['predicted_post_id' => 4211, 'confidence' => 'HIGH', 'evidence' => ['celebration']],
                    ],
                    'cross_batch_visual_similarity' => 'LOW',
                    'notes' => 'test',
                ])]]],
            ]),
        ]);

        $summary = $service->match($posts, $imagePaths);

        $this->assertSame(1.0, $summary['match_accuracy']);
        $this->assertSame(5, $summary['correct_matches']);
        $this->assertSame('LOW', $summary['cross_batch_visual_similarity']);
        $this->assertCount(5, $summary['confusion_matrix']);
    }

    public function test_pairwise_ranking_returns_winner_with_reason(): void
    {
        $a = Storage::disk('public')->path('a.png');
        $b = Storage::disk('public')->path('b.png');
        file_put_contents($a, $this->png());
        file_put_contents($b, $this->png());
        Http::fake([
            'https://openai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'winner' => 'IMAGE_A',
                    'semantic_hook' => 'IMAGE_A',
                    'visual_quality' => 'IMAGE_B',
                    'truth_safety' => 'TIE',
                    'distinctiveness' => 'IMAGE_A',
                    'publishability' => 'IMAGE_A',
                    'reason' => 'A shows the planning hook more clearly',
                ])]]],
            ]),
        ]);

        $result = app(PairwiseImageRankingService::class)
            ->compare($a, $b, ['semantic_target' => 'celebration planning', 'visual_hook' => 'hands arranging event decor']);

        $this->assertSame('IMAGE_A', $result['winner']);
        $this->assertStringContainsString('planning hook', $result['reason']);
    }

    public function test_customer_override_is_authoritative(): void
    {
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'Plan a rooftop celebration.', 'restaurant', 'en');
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $metadata['manager']['image']['customer_override'] = true;
        $post->forceFill(['metadata' => $metadata])->save();

        $summary = app(GreplioStep20EVisualPilotService::class)
            ->runForPostIds([(int) $post->id]);

        $this->assertSame('skipped', $summary['results'][0]['status']);
        Http::fake(['https://openai.test/*' => Http::response([], 500)]);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function passEval(array $overrides = []): array
    {
        return array_merge([
            'semantic_caption' => 'hands arranging an event table with place settings and festive decor',
            'semantic_alignment' => 9,
            'semantic_anchor_coverage' => 'STRONG',
            'visible_evidence' => ['event place settings', 'festive decor', 'arranging hands'],
            'semantic_hook_visible' => 'YES',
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
            'anatomy_quality' => null,
            'artifact_free_quality' => 9,
            'visual_dna_alignment' => 8,
            'stock_photo_cliche' => 'NO',
            'stock_cliche_reason' => '',
            'too_generic' => 'NO',
            'interchangeability_for_this_post' => 'LOW',
            'customer_publishable' => 'YES',
            'google_reality_safety' => 'PASS',
            'reason_codes' => [],
            'reason' => 'visible post-specific hook with strong pixel evidence',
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
                'semantic_hook_visible' => 'NO',
                'semantic_anchor_coverage' => 'NONE',
                'stock_photo_cliche' => 'YES',
                'interchangeability_for_this_post' => 'HIGH',
                'topic_relevance' => 'MODERATE',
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

    private function fakeChatPass(): void
    {
        Http::fake([
            'https://openai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($this->passEval())]]],
            ]),
        ]);
    }

    private function callCount(string $suffix): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair): bool => str_ends_with((string) $pair[0]->url(), $suffix))
            ->count();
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
