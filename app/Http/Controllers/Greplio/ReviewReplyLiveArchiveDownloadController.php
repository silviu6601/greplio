<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewReplyLiveArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 25C.0 — authenticated download of the single allow-listed live
 * regeneration archive.
 *
 * Like the forensic archive download, this controller accepts no file name or
 * path parameter (the path comes from configuration only) and requires an
 * authenticated tenant admin of the tenant in the URL. The archive never lives
 * under public/.
 */
class ReviewReplyLiveArchiveDownloadController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        TenantPermissionService $permissions,
        ReviewReplyLiveArchiveService $archive,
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
            ReviewReplyLiveArchiveService::ARCHIVE_NAME,
            ['Content-Type' => 'application/zip'],
        );
    }
}
