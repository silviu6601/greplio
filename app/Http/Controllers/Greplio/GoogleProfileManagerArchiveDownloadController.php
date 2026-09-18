<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerForensicArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 28A — authenticated download of the single allow-listed Google Profile
 * Manager shadow archive. Like the other private artifacts, the path comes from
 * configuration only, the caller must be a tenant admin/owner, and the ZIP
 * never lives under public/.
 */
class GoogleProfileManagerArchiveDownloadController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        TenantPermissionService $permissions,
        GoogleProfileManagerForensicArchiveService $archive,
    ): BinaryFileResponse {
        $user = $request->user();

        if ($user === null || ! $user->canAccessTenant($tenant)) {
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
            GoogleProfileManagerForensicArchiveService::ARCHIVE_NAME,
            ['Content-Type' => 'application/zip'],
        );
    }
}
