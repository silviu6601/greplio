<?php

namespace Tests\Feature;

class GreplioEmptyStatesTest extends FeatureTest
{
    public function test_major_greplio_resources_have_concise_empty_states(): void
    {
        $sources = [
            app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php') => 'Add your first monitored location',
            app_path('Filament/Dashboard/Resources/Reviews/ReviewResource.php') => 'No reviews synced yet',
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/ReviewRequestCampaignResource.php') => 'No review request campaigns yet',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php') => 'No QR review assets yet',
            app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php') => 'No staff tasks yet',
            app_path('Filament/Dashboard/Resources/AlertNotificationDeliveries/Tables/AlertNotificationDeliveriesTable.php') => 'No notifications yet',
            app_path('Filament/Dashboard/Resources/WeeklyReports/Tables/WeeklyReportsTable.php') => 'No HQ reports yet',
            app_path('Filament/Dashboard/Resources/ReviewReplyDrafts/ReviewReplyDraftResource.php') => 'No reply drafts yet',
            app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php') => 'No risk alerts yet',
            resource_path('views/filament/dashboard/pages/overview.blade.php') => 'Location comparisons appear after profile sync completes.',
        ];

        foreach ($sources as $path => $expectedText) {
            $this->assertStringContainsString($expectedText, file_get_contents($path));
        }
    }
}
