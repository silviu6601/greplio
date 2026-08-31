<?php

namespace App\Http\Controllers\Greplio;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Http\Controllers\Controller;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\TenantPermissionService;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReviewRequestCampaignLeadImportController extends Controller
{
    public function __invoke(Request $request, Tenant $tenant, ReviewRequestCampaign $campaign): RedirectResponse
    {
        $this->authorizeImport($tenant, $campaign);

        $request->validate([
            'csv_file' => [
                'nullable',
                'required_without:csv_content',
                'file',
                'max:5120',
                'mimes:csv,txt',
                'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel',
            ],
            'csv_content' => ['nullable', 'string'],
            'attestation' => ['required', 'accepted'],
        ], [
            'csv_file.required_without' => __('Upload a CSV file or paste CSV content.'),
            'attestation.required' => __('Confirm that you have permission to contact these customers before importing.'),
            'attestation.accepted' => __('Confirm that you have permission to contact these customers before importing.'),
        ]);

        $csvContent = $this->csvContent($request);

        if (blank($csvContent)) {
            throw ValidationException::withMessages([
                'csv_file' => __('Upload a CSV file or paste CSV content.'),
            ]);
        }

        $summary = app(ReviewRequestCampaignService::class)->importRecipients($campaign->refresh(), $csvContent);

        Notification::make()
            ->title(__('Imported :imported leads. Skipped :skipped rows.', [
                'imported' => $summary['imported_rows'],
                'skipped' => $summary['skipped_rows'],
            ]))
            ->body(__('Total rows: :total. Duplicates: :duplicates. Invalid: :invalid.', [
                'total' => $summary['total_rows'],
                'duplicates' => $summary['duplicate_rows'],
                'invalid' => $summary['invalid_rows'],
            ]))
            ->success()
            ->send();

        return redirect()
            ->to(ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign->id], panel: 'dashboard', tenant: $tenant))
            ->with('review_request_import_summary', $summary);
    }

    private function authorizeImport(Tenant $tenant, ReviewRequestCampaign $campaign): void
    {
        abort_unless(auth()->check(), 403);
        abort_unless($campaign->tenant_id === $tenant->id, 404);

        $hasPermission = app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        );

        abort_unless($hasPermission, 403);
    }

    private function csvContent(Request $request): string
    {
        if ($request->hasFile('csv_file')) {
            $path = $request->file('csv_file')?->getRealPath();

            if (is_string($path) && is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return (string) $request->input('csv_content', '');
    }
}
