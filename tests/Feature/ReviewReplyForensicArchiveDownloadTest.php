<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\File;

/**
 * Step 25A.2 — the forensic archive must be downloadable only by an
 * authorised tenant admin of the tenant in the URL, through a fixed
 * allow-listed path with no request-supplied file name.
 */
class ReviewReplyForensicArchiveDownloadTest extends FeatureTest
{
    private string $archivePath;

    protected function setUp(): void
    {
        parent::setUp();

        // FeatureTest disables exception handling globally; authorisation
        // failures are asserted as real HTTP responses here.
        $this->withExceptionHandling();

        $directory = storage_path('app/greplio/review/private/forensic-step25a2-test');
        File::ensureDirectoryExists($directory, 0755, true);

        $this->archivePath = $directory.'/'.ReviewReplyForensicArchiveService::ARCHIVE_NAME;
        File::put($this->archivePath, "PK\x03\x04 step25a2 test archive payload");

        config()->set('services.greplio.review_reply_forensic_archive_path', $this->archivePath);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->archivePath)) {
            File::delete($this->archivePath);
        }

        config()->offsetUnset('services.greplio.review_reply_forensic_archive_path');

        parent::tearDown();
    }

    public function test_tenant_admin_can_download_the_fixed_forensic_archive(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($user)->get(route('dashboard.review-reply-forensic-archive.download', $tenant));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString(
            ReviewReplyForensicArchiveService::ARCHIVE_NAME,
            (string) $response->headers->get('content-disposition'),
        );
        $this->assertSame(hash_file('sha256', $this->archivePath), hash('sha256', (string) $response->streamedContent()));
    }

    public function test_anonymous_download_is_denied(): void
    {
        $tenant = $this->createTenant();

        $response = $this->get(route('dashboard.review-reply-forensic-archive.download', $tenant));

        $response->assertRedirect();
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_admin_of_another_tenant_is_denied(): void
    {
        $targetTenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $otherUser = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherUser, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherUser)
            ->get(route('dashboard.review-reply-forensic-archive.download', $targetTenant))
            ->assertForbidden();
    }

    public function test_tenant_member_without_admin_role_is_denied(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user)
            ->get(route('dashboard.review-reply-forensic-archive.download', $tenant))
            ->assertForbidden();
    }
}
