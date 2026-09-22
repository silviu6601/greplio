<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewGrowthStep32cArtifact;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 32C — authenticated download of the single allow-listed Review Growth
 * Manager forensic artifact.
 *
 * The path comes from code only (never from a request parameter), the caller
 * must be a tenant admin/owner, and the archive never lives under public/.
 */
class ReviewGrowthArchiveDownloadController extends Controller
{
    public const ARCHIVE_LABEL = ReviewGrowthStep32cArtifact::LABEL;

    public function __invoke(
        Request $request,
        Tenant $tenant,
        TenantPermissionService $permissions,
    ): BinaryFileResponse {
        $user = $request->user();

        if ($user === null || ! $user->canAccessTenant($tenant)) {
            abort(403);
        }

        $roles = array_map('strtolower', $permissions->getTenantUserRoles($tenant, $user));

        if (! in_array('admin', $roles, true) && ! in_array('owner', $roles, true)) {
            abort(403);
        }

        $path = static::archivePath();

        if (! File::exists($path)) {
            abort(404);
        }

        return response()->download(
            $path,
            ReviewGrowthStep32cArtifact::LABEL.'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    public static function archivePath(): string
    {
        return app(ReviewGrowthStep32cArtifact::class)->archivePath();
    }
}
