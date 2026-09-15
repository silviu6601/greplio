<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 25A.2 — authenticated download of the single forensic archive.
 *
 * The controller accepts no file name or path parameter: the path comes from
 * configuration only, so directory traversal and arbitrary file reads are not
 * possible. Access requires an authenticated tenant admin of the tenant in the
 * URL; the archive itself never lives under public/.
 */
class ReviewReplyForensicArchiveDownloadController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        TenantPermissionService $permissions,
        ReviewReplyForensicArchiveService $archive,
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
            ReviewReplyForensicArchiveService::ARCHIVE_NAME,
            ['Content-Type' => 'application/zip'],
        );
    }
}
