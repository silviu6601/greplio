<?php

namespace Tests\Unit;

use App\Services\Prospects\PreparedWorkService;
use Tests\TestCase;

class PreparedWorkServiceTest extends TestCase
{
    private function buildFor(string $category, array $overrides = []): array
    {
        $profile = array_replace_recursive([
            'business_name' => 'Test Business',
            'primary_category' => ['displayName' => $category],
            'address' => ['locality' => 'Chicago'],
            'primary_category.serviceTypes' => [],
            'service_items' => [],
            'available_attributes' => [
                ['displayName' => 'Wheelchair accessible entrance'],
                ['displayName' => 'Credit cards'],
                ['displayName' => 'Appointment required'],
            ],
        ], $overrides);

        return app(PreparedWorkService::class)->build($profile, null, []);
    }

    public function test_non_healthcare_business_receives_no_patient_language_in_photo_plan(): void
    {
        $prepared = $this->buildFor('Marketing agency');
        $shotList = implode(' ', $prepared['photo_shot_list']);

        $this->assertStringNotContainsString('patient', mb_strtolower($shotList));
        $this->assertStringNotContainsString('treatment', mb_strtolower($shotList));
    }

    public function test_restaurant_posts_do_not_assume_appointments_or_gentle_care(): void
    {
        $prepared = $this->buildFor('Restaurant');
        $titles = collect($prepared['google_posts'])->pluck('title')->all();
        $bodies = collect($prepared['google_posts'])->pluck('body')->implode(' ');

        $this->assertNotContains('Book your appointment', $titles);
        $this->assertStringNotContainsString('gentle care', mb_strtolower($bodies));
    }

    public function test_healthcare_business_keeps_appropriate_patient_language(): void
    {
        $prepared = $this->buildFor('Dental clinic');
        $shotList = implode(' ', $prepared['photo_shot_list']);
        $titles = collect($prepared['google_posts'])->pluck('title')->all();

        $this->assertStringContainsString('patients', mb_strtolower($shotList));
        $this->assertContains('Book your appointment', $titles);
    }

    public function test_service_descriptions_are_clean_drafts_without_meta_wording(): void
    {
        $prepared = $this->buildFor('Dental clinic', [
            'primary_category' => [
                'displayName' => 'Dental clinic',
                'serviceTypes' => [['displayName' => 'Teeth whitening']],
            ],
        ]);
        $description = (string) $prepared['services'][0]['description'];

        $this->assertSame('We offer teeth whitening.', $description);
        $this->assertStringNotContainsString('Greplio prepared', $description);
    }
}
