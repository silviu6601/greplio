<?php

namespace Tests\Unit;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestions\ProfileFieldNormalizer;
use Tests\TestCase;

class ProfileFieldNormalizerTest extends TestCase
{
    public function test_extract_fields_from_title_romanian_business_hours(): void
    {
        $suggestion = new LocationSeoSuggestion([
            'title' => 'Completează programul de funcționare în Profilul C',
            'evidence' => [],
        ]);

        $fields = ProfileFieldNormalizer::extractFields($suggestion);

        $this->assertContains('business_hours', $fields);
    }

    public function test_extract_fields_from_title_romanian_mixed(): void
    {
        $suggestion = new LocationSeoSuggestion([
            'title' => 'Completează datele esențiale ale profilului Google',
            'evidence' => [],
        ]);

        $fields = ProfileFieldNormalizer::extractFields($suggestion);

        // Should detect concrete fields from the title — in this case
        // "datele esențiale" and "profilului" are other_profile_details tokens,
        // but there may also be other patterns in the title.
        // If only other_profile_details is found, fields should be empty.
        // The normalizer only returns other_profile_details when nothing concrete matched.
        $label = ProfileFieldNormalizer::buildLabel($fields);
        $this->assertStringNotContainsString('Update profile', $label);
        $this->assertStringNotContainsString('Completeaz', $label);
        $this->assertStringNotContainsString('Completează', $label);
    }

    public function test_build_label_single_field(): void
    {
        $label = ProfileFieldNormalizer::buildLabel(['website']);

        $this->assertStringContainsString('website', $label);
        $this->assertStringNotContainsString('Update profile', $label);
    }

    public function test_build_label_multiple_fields(): void
    {
        $label = ProfileFieldNormalizer::buildLabel(['website', 'phone', 'business_hours']);

        $this->assertStringContainsString('website', $label);
        $this->assertStringContainsString('phone number', $label);
        $this->assertStringContainsString('business hours', $label);
        $this->assertStringNotContainsString('Update profile', $label);
    }

    public function test_build_label_empty_fallback(): void
    {
        $label = ProfileFieldNormalizer::buildLabel([]);

        $this->assertStringContainsString('Complete missing', $label);
        $this->assertStringNotContainsString('Update profile', $label);
    }

    public function test_label_is_ugly_detects_update_profile(): void
    {
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('Update profile: Something'));
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('update profile: foo bar'));
    }

    public function test_label_is_ugly_detects_complete_missing(): void
    {
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('Complete missing profile field: website'));
    }

    public function test_label_is_ugly_detects_romanian_fragments(): void
    {
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('Completează Programul De Funcționare'));
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('Datele Esențiale Ale Profilului Google'));
        $this->assertTrue(ProfileFieldNormalizer::labelIsUgly('Informațiile Esențiale'));
    }

    public function test_label_is_ugly_passes_clean_labels(): void
    {
        $this->assertFalse(ProfileFieldNormalizer::labelIsUgly('Add website to Google Business Profile'));
        $this->assertFalse(ProfileFieldNormalizer::labelIsUgly('Add business hours to Google Business Profile'));
        $this->assertFalse(ProfileFieldNormalizer::labelIsUgly('Complete missing Google Business Profile details'));
    }

    public function test_label_is_not_truncated_under_80_chars(): void
    {
        $label = 'Add website to Google Business Profile';

        $this->assertFalse(ProfileFieldNormalizer::labelIsTruncated($label));
    }

    public function test_label_is_truncated_over_80_chars(): void
    {
        $label = 'Add website, phone number, business hours, address, business description, and business categories to Google Business Profile';

        $this->assertTrue(ProfileFieldNormalizer::labelIsTruncated($label));
    }

    public function test_field_label_returns_clean_canonical_name(): void
    {
        $label = ProfileFieldNormalizer::fieldLabel('business_hours');

        $this->assertSame('Add business hours to Google Business Profile', $label);
    }

    public function test_field_name_returns_human_readable(): void
    {
        $name = ProfileFieldNormalizer::fieldName('business_hours');

        $this->assertSame('business hours', $name);
    }
}
