<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Tables\BusinessProfileSnapshotsTable;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use Illuminate\Support\Facades\Http;
use ReflectionClass;

class TableBulkActionsTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_reply_drafts_have_safe_bulk_archive_and_delete_actions(): void
    {
        $source = $this->source(ReviewReplyDraftResource::class);

        foreach ([
            'BulkActionGroup::make',
            "BulkAction::make('bulkMarkReadyToPublish')",
            "BulkAction::make('bulkMarkManuallyPublished')",
            "BulkAction::make('bulkNeedsChanges')",
            "BulkAction::make('bulkArchive')",
            'DeleteBulkAction::make',
            'Delete selected records?',
            'ReviewReplyPublishPreparationService::class',
            'ReviewReplyManualPublishService::class',
            '->requiresConfirmation()',
            'tenant_id !== Filament::getTenant()->id',
            'Archived: :archived. Skipped: :skipped.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        $this->assertStringContainsString('public static function canDelete(Model $record): bool', $source);
        $this->assertStringContainsString('public static function canDeleteAny(): bool', $source);
    }

    public function test_reviews_have_safe_bulk_analyze_draft_generation_and_delete(): void
    {
        $source = $this->source(ReviewResource::class);

        foreach ([
            "BulkAction::make('analyzeSelectedReviews')",
            "BulkAction::make('generateReplyDrafts')",
            'DeleteAction::make',
            'DeleteBulkAction::make',
            'Delete selected records?',
            'ReviewIntelligenceService',
            'ReviewReplyDraftService',
            '->requiresConfirmation()',
            'tenant_id !== Filament::getTenant()->id',
            'Analyzed: :analyzed. Skipped: :skipped.',
            // Step 25C: AI generation is queued, so the bulk action reports the
            // number of reviews queued for background preparation.
            'Suggested replies queued: :queued. Skipped: :skipped.',
            'queueDraftForReview',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        $this->assertStringContainsString('public static function canDelete(Model $record): bool', $source);
        $this->assertStringContainsString('public static function canDeleteAny(): bool', $source);
    }

    public function test_risk_alerts_have_safe_resolve_reopen_and_delete_actions(): void
    {
        $source = $this->source(ReviewRiskAlertResource::class);

        foreach ([
            "Action::make('resolve')",
            "Action::make('reopen')",
            "BulkAction::make('resolveSelected')",
            "BulkAction::make('reopenSelected')",
            'DeleteAction::make',
            'DeleteBulkAction::make',
            'Delete selected records?',
            '->requiresConfirmation()',
            'tenant_id !== Filament::getTenant()->id',
            'Risk alert resolved.',
            'Risk alert reopened.',
            'Resolved :count selected risk alerts.',
            'Reopened :count selected risk alerts.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        $this->assertStringContainsString('public static function canDelete(Model $record): bool', $source);
    }

    public function test_sync_run_tables_retry_failed_runs_and_allow_gated_delete_actions(): void
    {
        $reviewSyncSource = $this->source(ReviewSyncRunResource::class);
        $profileSyncSource = $this->source(BusinessProfileSyncRunResource::class);

        foreach ([
            'ActionGroup::make',
            'DeleteAction::make',
            'DeleteBulkAction::make',
            'Delete selected records?',
            'public static function canDelete(Model $record): bool',
            'public static function canDeleteAny(): bool',
        ] as $expected) {
            $this->assertStringContainsString($expected, $reviewSyncSource);
            $this->assertStringContainsString($expected, $profileSyncSource);
        }

        $this->assertStringNotContainsString("Action::make('retryFailed')", $reviewSyncSource);
        $this->assertStringNotContainsString("Action::make('retryFailed')", $profileSyncSource);
        $this->assertStringNotContainsString('DataForSeoReviewSyncJob::dispatch', $reviewSyncSource);
        $this->assertStringNotContainsString('DataForSeoBusinessProfileSyncJob::dispatch', $profileSyncSource);
    }

    public function test_business_profile_snapshots_have_confirmed_tenant_scoped_delete_actions(): void
    {
        $source = $this->source(BusinessProfileSnapshotsTable::class);

        foreach ([
            "Action::make('deleteSnapshot')",
            "BulkAction::make('deleteSelectedSnapshots')",
            '->requiresConfirmation()',
            'tenant_id !== Filament::getTenant()->id',
            'This deletes only the selected imported Google profile data. It does not delete the location or reviews.',
            'This deletes selected imported Google profile data only. Locations, reviews, and monitoring history are kept.',
            'Deleted: :deleted. Skipped: :skipped.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }
    }

    public function test_table_action_sources_do_not_expose_raw_payloads_or_secrets(): void
    {
        $source = implode("\n", [
            $this->source(ReviewReplyDraftResource::class),
            $this->source(ReviewResource::class),
            $this->source(ReviewRiskAlertResource::class),
            $this->source(ReviewSyncRunResource::class),
            $this->source(BusinessProfileSyncRunResource::class),
            $this->source(BusinessProfileSnapshotsTable::class),
        ]);

        $this->assertStringNotContainsString('profile_image_url', $source);
        $this->assertStringNotContainsString('profile_url', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('payload_json', $source);
        $this->assertStringNotContainsString('api_key', strtolower($source));
        $this->assertStringNotContainsString('authorization', strtolower($source));
    }

    /**
     * @param  class-string  $class
     */
    private function source(string $class): string
    {
        return file_get_contents((new ReflectionClass($class))->getFileName());
    }
}
