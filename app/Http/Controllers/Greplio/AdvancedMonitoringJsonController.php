<?php

namespace App\Http\Controllers\Greplio;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\AdvancedMonitoringJson;
use App\Models\BusinessProfileSyncRun;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Http\Response;

class AdvancedMonitoringJsonController
{
    public function __invoke(Tenant $tenant, string $type, int $record): Response
    {
        $user = auth()->user();

        abort_unless($user !== null, 403);

        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        abort_unless(
            app(TenantPermissionService::class)->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            ),
            403,
        );

        $locationIds = app(LocationAccessService::class)->accessibleLocationIds($user, $tenant);
        abort_if($locationIds->isEmpty(), 404);

        $payload = match ($type) {
            'review-sync-run' => AdvancedMonitoringJson::reviewSyncRun(
                ReviewSyncRun::query()
                    ->with('location')
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->findOrFail($record),
            ),
            'business-profile-sync-run' => AdvancedMonitoringJson::businessProfileSyncRun(
                BusinessProfileSyncRun::query()
                    ->with(['location', 'businessProfileSnapshot'])
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->findOrFail($record),
            ),
            'google-live-check' => AdvancedMonitoringJson::googleLiveCheck(
                LocationSeoProviderTask::query()
                    ->with('location')
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->findOrFail($record),
            ),
            default => abort(404),
        };

        $json = AdvancedMonitoringJson::pretty($payload);

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }
}
