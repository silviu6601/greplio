<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use Database\Seeders\GreplioDemoSeeder;

class GreplioDemoSeederTest extends FeatureTest
{
    public function test_greplio_demo_seeder_creates_expected_tenant_scoped_records(): void
    {
        $this->seed(GreplioDemoSeeder::class);

        $tenant = Tenant::query()
            ->where('domain', 'greplio-demo')
            ->first();

        $this->assertNotNull($tenant);
        $this->assertSame(4, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThanOrEqual(20, Review::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_answered', false)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_answered', true)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_risky', true)->count());
        $this->assertGreaterThan(0, ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->where('status', ReviewRiskAlertStatus::OPEN)->count());
        $this->assertGreaterThan(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('status', ReviewReplyDraftStatus::DRAFT)->count());
        $this->assertGreaterThan(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)->count());
        $this->assertSame(1, BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(4, ReviewRequestAsset::query()->where('tenant_id', $tenant->id)->where('status', ReviewRequestAssetStatus::ACTIVE)->count());
        $this->assertGreaterThanOrEqual(12, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(4, ReviewSyncRun::query()->where('tenant_id', $tenant->id)->where('provider_slug', 'google')->count());

        $otherTenant = $this->createTenant();

        $this->assertSame(0, Review::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReviewRiskAlert::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReputationTask::query()->where('tenant_id', $otherTenant->id)->count());
    }
}
