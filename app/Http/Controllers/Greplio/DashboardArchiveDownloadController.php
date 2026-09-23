<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardStep36aArtifact;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 36A — authenticated download of the single allow-listed Dashboard
 * orchestration forensic artifact (tenant admin/owner only, code-owned path).
 */
class DashboardArchiveDownloadController extends Controller
{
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
            DashboardStep36aArtifact::LABEL.'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    public static function archivePath(): string
    {
        return storage_path('app/greplio/dashboard/'.DashboardStep36aArtifact::LABEL.'.zip');
    }
}
