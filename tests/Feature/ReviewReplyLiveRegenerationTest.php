<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewReplyLiveArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use ZipArchive;

/**
 * Step 25C.0 — live full-tenant regeneration plumbing.
 *
 * The batch itself is an operational DEV run (real provider calls); these tests
 * cover the parts that are code: which reviews the canonical runner queues and
 * which it must leave alone, the before/after snapshot writer, the package
 * builder and the authenticated single-archive download.
 */
class ReviewReplyLiveRegenerationTest extends FeatureTest
{
    private string $archivePath;

    private string $testDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withExceptionHandling();

        $directory = storage_path('app/greplio/review/private/live-step25c0-test');
        File::ensureDirectoryExists($directory, 0755, true);
        $this->testDirectory = $directory;
        $this->archivePath = $directory.'/'.ReviewReplyLiveArchiveService::ARCHIVE_NAME;
        config()->set('services.greplio.review_reply_live_archive_dir', $directory);
        $this->cleanSnapshotDirectories();
    }

    protected function tearDown(): void
    {
        if (File::exists($this->archivePath)) {
            File::delete($this->archivePath);
        }

        config()->offsetUnset('services.greplio.review_reply_live_archive_path');
        config()->offsetUnset('services.greplio.review_reply_live_archive_dir');
        $this->cleanSnapshotDirectories();

        parent::tearDown();
    }

    public function test_the_runner_queues_eligible_reviews_and_protects_published_drafts(): void
    {
        Queue::fake();

        [$tenant, $location] = $this->tenantWithLocation();
        $eligible = $this->review($tenant->id, $location->id, ['rating' => 4]);
        $published = $this->review($tenant->id, $location->id, ['rating' => 5, 'owner_answer' => 'Existing public reply.']);

        ReviewReplyDraft::factory()->create([
            'review_id' => $eligible->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $published->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
        ]);

        $runtFile = storage_path('app/greplio/review/private/live-step25c0-test/runtime.json');

        $this->artisan('greplio:review-reply-live-regenerate', [
            '--tenant' => $tenant->id,
            '--batch' => 5,
            '--poll-seconds' => 5,
            '--runtime-file' => $runtFile,
        ])->assertExitCode(1);

        Queue::assertPushed(
            GenerateReviewReplyDraftJob::class,
            fn (GenerateReviewReplyDraftJob $job): bool => $job->reviewId === $eligible->id && $job->force === true,
        );
        Queue::assertNotPushed(
            GenerateReviewReplyDraftJob::class,
            fn (GenerateReviewReplyDraftJob $job): bool => $job->reviewId === $published->id,
        );

        $runtime = json_decode((string) File::get($runtFile), true);
        $this->assertSame(1, $runtime['skipped_published_state']);
        $this->assertSame(1, $runtime['total_eligible']);
        $this->assertSame(1, $runtime['failed']);
        $this->assertStringContainsString('published_suggested_reply_is_protected', (string) json_encode($runtime['skipped_details']));
        $this->assertSame((string) config('queue.connections.redis-intelligence.queue'), $runtime['queue']);

        File::delete($runtFile);
    }

    public function test_the_runner_skips_an_owner_answered_review_without_a_draft(): void
    {
        Queue::fake();

        [$tenant, $location] = $this->tenantWithLocation();
        $answered = $this->review($tenant->id, $location->id, [
            'rating' => 5,
            'owner_answer' => 'Thanks for visiting.',
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);

        $runtFile = storage_path('app/greplio/review/private/live-step25c0-test/runtime-2.json');

        $this->artisan('greplio:review-reply-live-regenerate', [
            '--tenant' => $tenant->id,
            '--poll-seconds' => 5,
            '--runtime-file' => $runtFile,
        ])->assertExitCode(0);

        Queue::assertNotPushed(
            GenerateReviewReplyDraftJob::class,
            fn (GenerateReviewReplyDraftJob $job): bool => $job->reviewId === $answered->id,
        );

        $runtime = json_decode((string) File::get($runtFile), true);
        $this->assertSame(1, $runtime['skipped_domain_rule']);
        $this->assertSame(0, $runtime['total_eligible']);

        File::delete($runtFile);
    }

    public function test_the_runner_is_tenant_scoped(): void
    {
        Queue::fake();

        [$tenantA, $locationA] = $this->tenantWithLocation();
        [$tenantB, $locationB] = $this->tenantWithLocation();
        $foreignReview = $this->review($tenantB->id, $locationB->id);

        $runtFile = storage_path('app/greplio/review/private/live-step25c0-test/runtime-3.json');

        $this->artisan('greplio:review-reply-live-regenerate', [
            '--tenant' => $tenantA->id,
            '--poll-seconds' => 5,
            '--runtime-file' => $runtFile,
        ])->assertExitCode(0);

        Queue::assertNotPushed(
            GenerateReviewReplyDraftJob::class,
            fn (GenerateReviewReplyDraftJob $job): bool => $job->reviewId === $foreignReview->id,
        );

        $runtime = json_decode((string) File::get($runtFile), true);
        $this->assertSame(0, $runtime['total_reviews']);

        File::delete($runtFile);
        $locationA->delete();
    }

    public function test_snapshots_and_package_builder_produce_the_expected_archive_layout(): void
    {
        $archive = app(ReviewReplyLiveArchiveService::class);

        try {
            $archive->build(2, 'qa@example.test', [], []);
            $this->fail('Building without both snapshots must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('before and after snapshots', $exception->getMessage());
        }

        [$tenant, $location] = $this->tenantWithLocation();
        $review = $this->review($tenant->id, $location->id, ['rating' => 3, 'review_text' => 'Mixed visit.']);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Before reply.',
        ]);

        $before = $archive->snapshot($tenant->id, ReviewReplyLiveArchiveService::STAGE_BEFORE);
        $this->assertSame(1, $before['total_reviews']);
        $this->assertFileExists($before['directory'].'/all-reviews-before.csv');

        $after = $archive->snapshot($tenant->id, ReviewReplyLiveArchiveService::STAGE_AFTER);
        $this->assertSame(1, $after['total_reviews']);

        $result = $archive->build($tenant->id, 'qa@example.test', ['workers' => 1]);

        $this->assertTrue($result['valid']);
        $this->assertSame('PASS', $result['secret_scan']['result']);
        $this->assertStringContainsString('live-step25c0', $result['archive_path']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['archive_path']) === true);
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[] = $zip->getNameIndex($index);
        }

        $zip->close();

        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'before/all-reviews-before.json',
            'before/all-reviews-before.csv',
            'after/all-reviews-after.json',
            'after/all-reviews-after.csv',
            'after/readable-after-replies.md',
            'comparison/before-vs-after.csv',
            'comparison/regeneration-summary.md',
            'comparison/failures-skips-retries.md',
            'runtime/engine-config-sanitized.md',
            'runtime/horizon-status.txt',
            'runtime/queue-summary.txt',
            'runtime/repository-state.txt',
        ] as $expected) {
            $this->assertContains(ReviewReplyLiveArchiveService::ROOT_DIR_NAME.'/'.$expected, $entries);
        }

        $manifest = json_decode((string) File::get($result['archive_root'].'/MANIFEST.json'), true);
        $this->assertSame('PASS', $manifest['secret_scan']);
        $this->assertFalse($manifest['external_writes']['google_review_reply_publication']);
        $this->assertNotEmpty($manifest['repository_truth']['archive_generated_at_head']);

        File::delete($result['archive_path']);
    }

    public function test_the_live_archive_is_downloadable_only_by_a_tenant_admin(): void
    {
        File::put($this->archivePath, "PK\x03\x04 live step25c0 test archive payload");
        config()->set('services.greplio.review_reply_live_archive_path', $this->archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.review-reply-live-archive.download', $tenant));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString(
            ReviewReplyLiveArchiveService::ARCHIVE_NAME,
            (string) $response->headers->get('content-disposition'),
        );

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)->get(route('dashboard.review-reply-live-archive.download', $tenant))->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.review-reply-live-archive.download', $tenant))->assertRedirect();
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantWithLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function review(int $tenantId, int $locationId, array $attributes = []): Review
    {
        return Review::factory()->create(array_merge([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'rating' => 4,
            'review_text' => 'Good service.',
            'original_language' => 'en',
            'is_answered' => false,
            'has_owner_answer' => false,
        ], $attributes));
    }

    private function cleanSnapshotDirectories(): void
    {
        foreach ([ReviewReplyLiveArchiveService::ROOT_DIR_NAME, 'before', 'after'] as $folder) {
            $path = $this->testDirectory.'/'.$folder;

            if (File::isDirectory($path)) {
                File::deleteDirectory($path);
            }
        }

        foreach (File::glob($this->testDirectory.'/runtime*.json') as $file) {
            File::delete($file);
        }
    }
}
