<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\TenantPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 31A — authenticated download of the single allow-listed Local
 * Visibility forensic artifact.
 *
 * The path comes from code only (never a request parameter), the caller must
 * be a tenant admin/owner, and the ZIP never lives under public/.
 */
class LocalVisibilityArchiveDownloadController extends Controller
{
    public const ARCHIVE_LABEL = 'greplio-local-visibility-step31a';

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
            self::ARCHIVE_LABEL.'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    public static function archivePath(): string
    {
        $configured = config('services.greplio.local_visibility_archive_path');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return storage_path('app/greplio/local-visibility/'.self::ARCHIVE_LABEL.'.zip');
    }
}
