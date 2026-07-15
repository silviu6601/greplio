<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use Illuminate\Support\Facades\Storage;

class GreplioExportReviewRepliesCommandTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_command_exports_tenant_scoped_jsonl_with_safe_unicode_fields_and_source_counts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Cafeneaua Ștefan',
            'city' => 'București',
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => "Excelentă cafeaua.\nMulțumesc!",
            'reviewer_name' => 'Ștefan',
            'raw_payload' => [
                'access_token' => 'raw-secret-token',
                'authorization' => 'Bearer raw-secret-auth',
            ],
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'draft_text' => 'Vă mulțumim pentru recenzie!',
            'metadata' => [
                'generation_source' => 'ai',
                'provider_attempted' => true,
                'provider_succeeded' => true,
                'local_variant_used' => true,
                'provider_rejected_reason' => 'rating_only_duplicate',
                'final_selection_reason' => 'local_variant_selected_after_duplicate',
                'provider' => 'openai',
                'model' => 'gpt-test',
                'prompt_version' => 'v-test',
                'generator_metadata' => [
                    'reasoning_effort' => 'low',
                    'max_output_tokens' => 800,
                    'raw_response' => 'full-debug-json-secret',
                ],
                'review_aspects_present' => true,
                'review_aspects_available_labels' => ['Service', 'Atmosphere'],
                'review_aspects_used' => true,
                'review_aspects_used_labels' => ['Service'],
                'prompt_included_review_aspects' => true,
                'api_key' => 'draft-secret-key',
            ],
        ]);
        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        Review::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLocation->id,
            'review_text' => 'other-tenant-secret-review',
        ]);

        $this->artisan('greplio:export-review-replies', ['--tenant' => $tenant->id])
            ->expectsOutputToContain('Total exported: 1')
            ->expectsOutputToContain('A count: 1')
            ->expectsOutputToContain('F count: 0')
            ->expectsOutputToContain('M count: 0')
            ->expectsOutputToContain('U count: 0')
            ->expectsOutputToContain('blank source count: 0')
            ->expectsOutputToContain('provider_attempted=no count: 0')
            ->expectsOutputToContain('provider_succeeded=no count: 0')
            ->expectsOutputToContain('Export file: ')
            ->assertSuccessful();

        $contents = Storage::disk('local')->get($this->onlyExportPath('jsonl'));
        $rows = array_values(array_filter(explode("\n", $contents)));
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('Cafeneaua Ștefan', $contents);
        $this->assertStringContainsString('Excelentă cafeaua.', $contents);
        $this->assertStringContainsString('Vă mulțumim pentru recenzie!', $contents);
        $this->assertStringNotContainsString('raw-secret-token', $contents);
        $this->assertStringNotContainsString('raw-secret-auth', $contents);
        $this->assertStringNotContainsString('full-debug-json-secret', $contents);
        $this->assertStringNotContainsString('draft-secret-key', $contents);
        $this->assertStringNotContainsString('other-tenant-secret-review', $contents);
        $row = json_decode($rows[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($tenant->id, $row['tenant_id']);
        $this->assertTrue($row['local_variant_used']);
        $this->assertSame('rating_only_duplicate', $row['provider_rejected_reason']);
        $this->assertSame('local_variant_selected_after_duplicate', $row['final_selection_reason']);
        $this->assertTrue($row['review_aspects_present']);
        $this->assertSame(['Service', 'Atmosphere'], $row['review_aspects_available_labels']);
        $this->assertTrue($row['review_aspects_used']);
        $this->assertSame(['Service'], $row['review_aspects_used_labels']);
        $this->assertTrue($row['prompt_included_review_aspects']);
    }

    public function test_command_exports_csv_with_quoted_multiline_unicode_values(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => "Foarte bun, într-adevăr.\nRevenim curând!",
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'draft_text' => "Mulțumim, cu drag!\nVă așteptăm.",
            'metadata' => [
                'review_aspects_present' => true,
                'review_aspects_available_labels' => ['Service', 'Atmosphere'],
                'review_aspects_used' => true,
                'review_aspects_used_labels' => ['Atmosphere'],
                'prompt_included_review_aspects' => true,
            ],
        ]);

        $this->artisan('greplio:export-review-replies', [
            '--tenant' => $tenant->id,
            '--format' => 'csv',
        ])->assertSuccessful();

        $contents = Storage::disk('local')->get($this->onlyExportPath('csv'));
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);
        $headers = fgetcsv($handle, escape: '');
        $values = fgetcsv($handle, escape: '');
        fclose($handle);

        $row = array_combine($headers, $values);
        $this->assertSame("Foarte bun, într-adevăr.\nRevenim curând!", $row['review_text']);
        $this->assertSame("Mulțumim, cu drag!\nVă așteptăm.", $row['suggested_reply']);
        $this->assertSame('["Atmosphere"]', $row['review_aspects_used_labels']);
        $this->assertSame('["Service","Atmosphere"]', $row['review_aspects_available_labels']);
    }

    public function test_export_includes_original_and_exact_reply_source_text(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'Excellent service.',
            'original_review_text' => 'Excellent service en français.',
            'original_language' => 'fr',
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'metadata' => [
                'generation_source' => 'ai',
                'provider_attempted' => true,
                'provider_succeeded' => true,
                'text_used_for_reply' => 'Excellent service en français.',
                'reply_language_source' => 'original_review_text',
            ],
        ]);

        $this->artisan('greplio:export-review-replies', ['--tenant' => $tenant->id])->assertSuccessful();

        $row = json_decode(trim(Storage::disk('local')->get($this->onlyExportPath('jsonl'))), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Excellent service en français.', $row['original_review_text']);
        $this->assertSame('Excellent service en français.', $row['text_used_for_reply']);
        $this->assertSame('original_review_text', $row['text_used_for_reply_source']);
        $this->assertFalse($row['provider_original_language_without_original_text']);
    }

    public function test_default_limit_exports_only_the_newest_200_reviews(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->count(201)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $this->artisan('greplio:export-review-replies', ['--tenant' => $tenant->id])
            ->expectsOutputToContain('Total exported: 200')
            ->assertSuccessful();

        $rows = array_values(array_filter(explode("\n", Storage::disk('local')->get($this->onlyExportPath('jsonl')))));
        $this->assertCount(200, $rows);
    }

    public function test_custom_limit_works(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $this->artisan('greplio:export-review-replies', [
            '--tenant' => $tenant->id,
            '--limit' => 2,
        ])->expectsOutputToContain('Total exported: 2')
            ->assertSuccessful();
    }

    public function test_all_ignores_limit_and_exports_every_review(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $reviews = Review::factory()->count(5)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        foreach (['ai', 'fallback', 'manual', 'unknown'] as $index => $source) {
            ReviewReplyDraft::factory()->create([
                'review_id' => $reviews[$index]->id,
                'metadata' => [
                    'generation_source' => $source,
                    'provider_attempted' => $source === 'ai',
                    'provider_succeeded' => $source === 'ai',
                ],
            ]);
        }

        $this->artisan('greplio:export-review-replies', [
            '--tenant' => $tenant->id,
            '--limit' => 1,
            '--all' => true,
        ])->expectsOutputToContain('Total exported: 5')
            ->expectsOutputToContain('A count: 1')
            ->expectsOutputToContain('F count: 1')
            ->expectsOutputToContain('M count: 1')
            ->expectsOutputToContain('U count: 1')
            ->expectsOutputToContain('blank source count: 1')
            ->expectsOutputToContain('provider_attempted=no count: 4')
            ->expectsOutputToContain('provider_succeeded=no count: 4')
            ->assertSuccessful();
    }

    private function onlyExportPath(string $extension): string
    {
        $files = Storage::disk('local')->files('greplio/exports');
        $matchingFiles = array_values(array_filter(
            $files,
            fn (string $path): bool => str_ends_with($path, '.'.$extension),
        ));

        $this->assertCount(1, $matchingFiles);

        return $matchingFiles[0];
    }

    public function test_export_never_uses_source_display_published_and_includes_reply_status(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'Great coffee.',
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you!',
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'draft_text' => 'Vă mulțumim!',
            'metadata' => [
                'generation_source' => 'ai',
                'provider_attempted' => true,
                'provider_succeeded' => true,
            ],
        ]);

        $this->artisan('greplio:export-review-replies', ['--tenant' => $tenant->id])->assertSuccessful();

        $contents = Storage::disk('local')->get($this->onlyExportPath('jsonl'));
        $row = json_decode(trim($contents), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotSame('Published', $row['source_display']);
        $this->assertContains($row['source_display'], ['A', 'F', 'M', 'U', '']);
        $this->assertSame('Published', $row['reply_status']);
        $this->assertTrue($row['has_google_owner_reply']);
        $this->assertTrue($row['is_actual_google_published']);
        $this->assertSame('Thank you!', $row['google_owner_reply_text']);
        $this->assertSame('A.I.', $row['reply_source_label']);
        $this->assertNotEmpty($row['review_origin_label']);
    }
}
