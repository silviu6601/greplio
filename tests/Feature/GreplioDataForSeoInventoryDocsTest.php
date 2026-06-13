<?php

namespace Tests\Feature;

class GreplioDataForSeoInventoryDocsTest extends FeatureTest
{
    public function test_inventory_doc_lists_dataforseo_commands_jobs_services_tables_and_queues(): void
    {
        $path = base_path('docs/greplio-dataforseo-inventory.md');

        $this->assertFileExists($path);

        $contents = file_get_contents($path);

        foreach ([
            'greplio:check-dataforseo-review-tasks',
            'greplio:check-dataforseo-business-profile-tasks',
            'greplio:sync-location-seo-data',
            'LocationBootstrapService',
            'DataForSeoReviewSyncJob',
            'DataForSeoBusinessProfileSyncJob',
            'SyncLocationSeoDataJob',
            'DataForSeoClient',
            'DataForSeoBusinessProfileProvider',
            'DataForSeoLocalEventDiscoveryProvider',
            'review_sync_runs',
            'business_profile_sync_runs',
            'location_seo_provider_tasks',
            'location_seo_suggestions',
            'dataforseo',
            'seo',
            'task_post',
            'task_get',
            'tenant_id',
            'location_id',
            'Dashboard rating source rule',
            'business_profile_snapshots` is canonical',
            'sum(rating * review_count) / sum(review_count)',
            'Synced `reviews` rows may represent only the latest review sample',
            'KPI cards for current values',
        ] as $expected) {
            $this->assertStringContainsString($expected, $contents);
        }
    }

    public function test_live_runbook_documents_safe_manual_provider_testing(): void
    {
        $path = base_path('docs/greplio-dataforseo-live-test-runbook.md');

        $this->assertFileExists($path);

        $contents = file_get_contents($path);

        foreach ([
            'staging',
            'php artisan greplio:dataforseo-live-check --tenant=TENANT --operation=all --dry-run',
            '--execute --confirm-live-provider',
            'php artisan horizon:status',
            'php artisan greplio:failed-jobs-audit --include-seo-data',
            'review_sync_runs',
            'business_profile_snapshots',
            'location_seo_provider_tasks',
            'DataForSEO account limits/credits',
        ] as $expected) {
            $this->assertStringContainsString($expected, $contents);
        }
    }
}
