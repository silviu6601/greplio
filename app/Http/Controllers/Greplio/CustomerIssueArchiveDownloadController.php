<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueForensicArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 26A.1 — authenticated download of the single allow-listed Customer Issue
 * Intelligence forensic archive.
 *
 * Like the other private artifact downloads, this controller accepts no file
 * name or path parameter (the path comes from configuration only), requires an
 * authenticated tenant admin/owner, and the archive never lives under public/.
 */
class CustomerIssueArchiveDownloadController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        TenantPermissionService $permissions,
        CustomerIssueForensicArchiveService $archive,
    ): BinaryFileResponse {
        $user = $request->user();

        if ($user === null) {
            abort(403);
        }

        if (! $user->canAccessTenant($tenant)) {
            abort(403);
        }

        $roles = array_map('strtolower', $permissions->getTenantUserRoles($tenant, $user));

        if (! in_array('admin', $roles, true) && ! in_array('owner', $roles, true)) {
            abort(403);
        }

        $path = $archive->archivePath();

        if (! File::exists($path)) {
            abort(404);
        }

        return response()->download(
            $path,
            CustomerIssueForensicArchiveService::ARCHIVE_NAME,
            ['Content-Type' => 'application/zip'],
        );
    }
}
