<?php

namespace Tests\Feature;

use App\Constants\GreplioVisual;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20C visual-quality correction: benefit-first / human-first dental
 * concepts, abstract location mood, literal-dental bans and quality high.
 */
class GreplioHumanFirstVisualQualityStep20CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
    }

    public function test_cleaning_concept_is_human_lifestyle_with_smiling_adult(): void
    {
        $context = $this->contextFor('Professional dental cleaning keeps your smile feeling fresh and healthy.');

        $this->assertSame(GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('smiling adult', $context['subject']);
        $this->assertStringContainsString('fresh', strtolower((string) $context['emotional_direction']));
        $this->assertStringNotContainsString('chair', strtolower((string) $context['scene']));
    }

    public function test_whitening_concept_is_human_portrait(): void
    {
        $context = $this->contextFor('Teeth whitening for a brighter, natural smile.');

        $this->assertSame(GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT, $context['visual_archetype']);
        $this->assertStringContainsString('portrait', strtolower((string) $context['subject']));
        $this->assertStringContainsString('natural authentic smile', strtolower((string) $context['primary_human_subject']));
    }

    public function test_implant_concept_is_human_lifestyle_with_mature_adult(): void
    {
        $context = $this->contextFor('Dental implants for a confident, complete smile.');

        $this->assertSame(GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('45–70', $context['subject']);
        $this->assertStringContainsString('not the implant', strtolower((string) $context['safe_visual_metaphor']));
    }

    public function test_childrens_dentistry_uses_family_lifestyle(): void
    {
        $context = $this->contextFor('Gentle children’s dentistry keeps young smiles healthy and happy.');

        $this->assertSame(GreplioVisual::ARCHETYPE_FAMILY_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('family', strtolower((string) $context['subject']));
    }

    public function test_seasonal_dental_post_uses_seasonal_lifestyle(): void
    {
        $context = $this->contextFor('Winter dental checkup reminder before the holidays.');

        $this->assertSame(GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('seasonal', strtolower((string) $context['scene']));
        $this->assertStringContainsString('never a decorated office', strtolower((string) $context['scene']));
    }

    public function test_dental_equipment_is_forbidden_by_default_in_context(): void
    {
        $context = $this->contextFor('Professional dental cleaning keeps your smile feeling fresh and healthy.');
        $joined = strtolower(implode(' ', $context['forbidden_elements']));

        foreach ([
            'dental chair',
            'dental operatory',
            'treatment room',
            'dental instruments',
            'dental lamp',
            'dental drill',
            'tooth model',
            'implant hardware model',
            'dentures model',
            'x-ray',
            'scrubs',
        ] as $needle) {
            $this->assertStringContainsString($needle, $joined);
        }
    }

    public function test_miami_dental_prompt_never_contains_literal_location_or_clinic(): void
    {
        $direction = $this->directionFor('Professional dental cleaning keeps your smile feeling fresh and healthy.');
        $lower = strtolower($direction);

        $this->assertStringContainsString('Show a high-end editorial lifestyle photograph', $direction);
        $this->assertStringContainsString('warm natural daylight', $lower);
        $this->assertStringContainsString('no clinic', $lower);
        foreach (['miami', 'south florida', 'skyline', 'waterfront', 'palm', 'florida'] as $needle) {
            $this->assertStringNotContainsString($needle, $lower);
        }
    }

    public function test_generator_prompt_is_positive_first_and_omits_business_name_and_city(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation('Miami Dental Demo Practice');
        $post = $this->managerDraft($tenant, $location, 'Teeth whitening for a brighter, natural smile.');

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        app(GooglePostImageGenerator::class)->generate($post);

        Http::assertSent(function ($request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'GENERIC_VISUAL_INTENT')
                && str_contains($prompt, 'fictional, business-generic')
                && ! str_contains(strtolower($prompt), 'miami')
                && ! str_contains(strtolower($prompt), 'demo dental')
                && ! str_contains(strtolower($prompt), 'clinic')
                && ! str_contains(strtolower($prompt), 'in miami')
                && str_contains(strtolower($prompt), 'business-reality firewall');
        });
    }

    public function test_canonical_quality_default_is_high(): void
    {
        $config = (string) file_get_contents(config_path('services.php'));
        $this->assertStringContainsString("env('GREPLIO_GOOGLE_POST_IMAGE_QUALITY', 'high')", $config);
        $this->assertStringContainsString('GREPLIO_GOOGLE_POST_IMAGE_QUALITY=high', (string) file_get_contents(base_path('.env.example')));
        $this->assertSame('high', config('services.greplio.google_post_image_quality'));
    }

    /**
     * @return array<string, mixed>
     */
    private function contextFor(string $text): array
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, $text);

        return app(GoogleContentManagerVisualServices::class)->contextFor($post, $tenant);
    }

    private function directionFor(string $text): string
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, $text);

        return app(GoogleContentManagerVisualServices::class)->visualDirection($post, $tenant);
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantWithDentalLocation(string $name = 'Demo Dental Practice'): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Miami',
            'state' => 'FL',
            'country' => 'US',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dentist',
        ]);

        return [$tenant, $location];
    }

    private function managerDraft(Tenant $tenant, Location $location, string $text): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Test dental post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);
    }

    private function imageBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 190, 120, 60);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
