<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\VisualSynthesis\GreplioBusinessVisualDnaService;
use App\Services\Greplio\VisualSynthesis\GreplioPostGraphicComposer;
use App\Services\Greplio\VisualSynthesis\GreplioPremiumAbstractPromptCompiler;
use App\Services\Greplio\VisualSynthesis\GreplioPremiumEditorialPlanner;
use App\Services\Greplio\VisualSynthesis\GreplioVisualGoldenSet;
use App\Services\Greplio\VisualSynthesis\GreplioVisualMotifLibrary;
use App\Services\Greplio\VisualSynthesis\GreplioVisualSemanticKernelService;
use App\Services\Greplio\VisualSynthesis\GreplioVisualTruthEnvelopeService;
use App\Services\Greplio\VisualSynthesis\PremiumAbstractVisualGateDecisionService;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20G — Premium Abstract / Branded Editorial Image System V1.
 */
class GreplioPremiumAbstractEditorialStep20GTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_motif_families_are_distinct_across_step20f_posts(): void
    {
        $cases = [
            ['Rooftop Bars NYC', 'Plan parties and celebrations at rooftop bar venues.', 'restaurant', 'en', 'CELEBRATION'],
            ['Berăria Veche', 'Ne dorim ca fiecare vizită să fie plăcută. În perioadele aglomerate, timpul de așteptare poate varia.', 'restaurant', 'ro', 'SERVICE_EXPERIENCE'],
            ['La Umbreluțe', 'Atmosfera, echipa și serviciul sunt apreciate; feedbackul ne ajută să fim mai buni.', 'restaurant', 'ro', 'CUSTOMER_FEEDBACK'],
            ['RoofTop at Exchange Place', 'Guests share feedback about service and booking. Current booking information is kept on this profile.', 'restaurant', 'en', 'VISIT_PLANNING'],
            ['Dental Clinic Demo Postify', 'Îngrijirea dentară de început de septembrie: cereți informații înainte de vizită.', 'dental', 'ro', 'PREVENTIVE_CARE'],
        ];
        $families = [];
        foreach ($cases as [$name, $text, $category, $language, $expected]) {
            [, , $post] = $this->postFor($name, $text, $category, $language);
            $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
            $envelope = $envelopeService->envelopeFor($post, $category);
            $resolved = $envelopeService->resolveCategory($post);
            $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, $resolved['group'], $language);
            $family = app(GreplioVisualMotifLibrary::class)->resolveFamily($kernel, $text);
            $this->assertSame($expected, $family);
            $families[] = $family;
        }
        $this->assertCount(5, array_unique($families));
    }

    public function test_planner_returns_two_premium_concepts_with_headline_and_no_people_default(): void
    {
        [, , $post] = $this->postFor('La Umbreluțe', 'Feedbackul despre atmosferă și echipă ne ajută să fim mai buni.', 'restaurant', 'ro');
        $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
        $envelope = $envelopeService->envelopeFor($post, 'restaurant');
        $resolved = $envelopeService->resolveCategory($post);
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, $resolved['group'], 'ro');
        $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
        $plan = app(GreplioPremiumEditorialPlanner::class)->plan($post, $kernel, $envelope, $dna, 'CUSTOMER_FEEDBACK');

        $this->assertCount(2, $plan['concepts']);
        $this->assertNotEmpty($plan['headline']);
        foreach ($plan['concepts'] as $concept) {
            $this->assertNotEmpty($concept['abstraction_level']);
            $this->assertNotEmpty($concept['text_safe_area']);
            $this->assertNotEmpty($concept['unique_visual_idea']);
            $this->assertStringNotContainsStringIgnoringCase('smiling woman', $concept['unique_visual_idea']);
            $this->assertStringNotContainsStringIgnoringCase('diners', $concept['unique_visual_idea']);
        }
    }

    public function test_prompt_is_text_free_and_omits_business_name(): void
    {
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Îngrijire dentară în septembrie: cereți informații.', 'dental', 'ro');
        $envelopeService = app(GreplioVisualTruthEnvelopeService::class);
        $envelope = $envelopeService->envelopeFor($post, 'dental');
        $resolved = $envelopeService->resolveCategory($post);
        $kernel = app(GreplioVisualSemanticKernelService::class)->kernelFor($post, $resolved['group'], 'ro');
        $dna = app(GreplioBusinessVisualDnaService::class)->dnaFor($post);
        $concept = app(GreplioPremiumEditorialPlanner::class)->plan($post, $kernel, $envelope, $dna, 'PREVENTIVE_CARE')['concepts'][0];
        $prompt = app(GreplioPremiumAbstractPromptCompiler::class)->compile($kernel, $envelope, $dna, $concept);

        $lower = mb_strtolower($prompt);
        $this->assertStringContainsString('no written words, letters, numbers', $prompt);
        $this->assertStringContainsString('no people', $lower);
        $this->assertStringNotContainsStringIgnoringCase('Dental Clinic Demo Postify', $prompt);
        $this->assertStringNotContainsStringIgnoringCase('Iași', $prompt);
    }

    public function test_premium_gate_accepts_only_agency_quality_non_generic_background(): void
    {
        $gate = app(PremiumAbstractVisualGateDecisionService::class);
        $pass = $gate->decide($this->passEval());
        $this->assertTrue($pass['passed']);
        $this->assertSame([], $pass['reason_codes']);

        $random = $gate->decide($this->passEval(['random_abstract_art' => 'YES']));
        $this->assertFalse($random['passed']);
        $this->assertContains('RANDOM_ABSTRACT_ART', $random['reason_codes']);

        $overdesigned = $gate->decide($this->passEval(['overdesigned' => 'YES']));
        $this->assertContains('OVERDESIGNED', $overdesigned['reason_codes']);

        $template = $gate->decide($this->passEval(['template_like' => 'YES', 'premium_visual_quality' => 'NO']));
        $this->assertContains('TEMPLATE_LIKE', $template['reason_codes']);
        $this->assertContains('NOT_PREMIUM_QUALITY', $template['reason_codes']);
    }

    public function test_composer_renders_deterministic_versions_without_fake_logo(): void
    {
        $bg = Storage::disk('public')->path('bg.png');
        $im = imagecreatetruecolor(1024, 1024);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 32, 40));
        imagepng($im, $bg);
        imagedestroy($im);

        $result = app(GreplioPostGraphicComposer::class)->compose($bg, [
            'headline' => 'Plan Your Celebration',
            'business_name' => 'Rooftop Bars NYC',
            'text_safe_area' => 'BOTTOM',
        ]);

        $this->assertNotNull($result['path_a']);
        $this->assertNotNull($result['path_b']);
        $this->assertSame('Plan Your Celebration', $result['headline']);
        $this->assertFalse($result['logo_used']);
        $this->assertFileExists(Storage::disk('public')->path((string) $result['path_a']));
        $this->assertFileExists(Storage::disk('public')->path((string) $result['path_b']));
        $size = getimagesize(Storage::disk('public')->path((string) $result['path_b']));
        $this->assertSame([1024, 1024], [$size[0], $size[1]]);
    }

    public function test_golden_set_contains_step20f_human_failures(): void
    {
        $golden = app(GreplioVisualGoldenSet::class);
        $this->assertCount(18, $golden->allHumanItems());
        $this->assertCount(5, $golden->step20fItems());
        $codes = $golden->step20fItems()[0]['human_reason_codes'];
        $this->assertContains('REPETITIVE_HOSPITALITY_SCENE', $codes);
        $this->assertContains('INSUFFICIENT_BRAND_DISTINCTION', $codes);
        $this->assertContains('GENERIC_PHOTOGRAPHY', $codes);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function passEval(array $overrides = []): array
    {
        return array_merge([
            'semantic_caption' => 'refined abstract composition with warm event-light bokeh and ribbon forms',
            'topic_cue_visible' => 'YES',
            'semantic_relevance' => 'STRONG',
            'semantic_anchor_coverage' => 'STRONG',
            'visible_evidence' => ['event-light bokeh', 'ribbon forms', 'glass reflections'],
            'premium_visual_quality' => 'YES',
            'abstract_semantic_relevance' => 9,
            'brand_style_alignment' => 8,
            'composition_balance' => 9,
            'text_safe_area_success' => 'YES',
            'overdesigned' => 'NO',
            'template_like' => 'NO',
            'too_generic' => 'NO',
            'stock_photo_cliche' => 'NO',
            'random_abstract_art' => 'NO',
            'visible_text' => 'NO',
            'fake_business_reality' => 'NO',
            'business_reality_risk' => 'LOW',
            'agency_delivery_quality' => 'YES',
            'customer_publishable' => 'YES',
            'google_reality_safety' => 'PASS',
            'reason_codes' => [],
            'reason' => 'premium abstract background with clear topic cue',
        ], $overrides);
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
