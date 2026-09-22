<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewReportStep33aArtifact;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 33A — authenticated download of the single allow-listed Reports forensic
 * artifact. The path is code-owned, the caller must be tenant admin/owner, and
 * the archive never lives under public/.
 */
class ReportsArchiveDownloadController extends Controller
{
    public const ARCHIVE_LABEL = ReviewReportStep33aArtifact::LABEL;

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
            ReviewReportStep33aArtifact::LABEL.'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    public static function archivePath(): string
    {
        return app(ReviewReportStep33aArtifact::class)->archivePath();
    }
}
