<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;

class ReviewRequestRecipientImportTest extends FeatureTest
{
    public function test_sample_csv_contains_expected_headers_without_review_url(): void
    {
        $content = app(ReviewRequestSampleCsvService::class)->content();

        $this->assertStringStartsWith('first_name,last_name,email,phone,email_consent,sms_consent,channel_preference', $content);
        $this->assertStringNotContainsString('review_url', $content);
        $this->assertStringContainsString('ana@example.com', $content);
    }

    public function test_csv_import_imports_valid_rows_and_skips_invalid_or_duplicate_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'email' => 'duplicate@example.com',
        ]);

        $csv = implode("\n", [
            'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
            'Ana,Example,ana@example.com,+15555550101,yes,yes,both',
            'Bad,Email,not-an-email,,yes,no,email',
            'Missing,Contact,,,yes,yes,both',
            'Dupe,Example,duplicate@example.com,,yes,no,email',
            '',
        ]);

        $summary = app(ReviewRequestRecipientImportService::class)->import($tenant, $location, $csv);

        $this->assertSame(4, $summary['total_rows']);
        $this->assertSame(2, $summary['imported_rows']);
        $this->assertSame(2, $summary['skipped_rows']);
        $this->assertSame(2, $summary['invalid_rows']);
        $this->assertSame(0, $summary['duplicate_rows']);
        $this->assertTrue(ReviewRequestRecipient::query()->where('email', 'ana@example.com')->exists());
        $this->assertContains(ReviewRequestRecipient::query()->where('email', 'duplicate@example.com')->firstOrFail()->id, $summary['recipient_ids']);
    }
}
