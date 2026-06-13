<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;

class LocationScopedDashboardTest extends FeatureTest
{
    public function test_overview_counts_only_accessible_locations(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Airport']);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
        ]);

        $reviewA = Review::factory()->create(['location_id' => $locationA->id, 'rating' => 5, 'is_answered' => false]);
        Review::factory()->create(['location_id' => $locationB->id, 'rating' => 1, 'is_answered' => false]);
        ReviewReplyDraft::factory()->create(['review_id' => $reviewA->id, 'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL]);
        ReviewRiskAlert::factory()->create(['review_id' => $reviewA->id, 'status' => ReviewRiskAlertStatus::OPEN, 'severity' => 'critical']);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $overview = new Overview;
        $overview->mount();
        $data = $overview->overviewData();

        $this->assertSame([$locationA->id => 'Downtown'], $overview->locationOptions());
        $this->assertSame(0, $data['stats']['canonical_total_reviews']);
        $this->assertSame(1, $data['stats']['unanswered_reviews']);
        $this->assertSame(1, $data['stats']['pending_reply_drafts']);
        $this->assertSame(1, $data['stats']['high_critical_alerts']);
        $this->assertCount(1, $data['locations']);
        $this->assertSame('Downtown', $data['locations'][0]['location']);
    }

    public function test_unassigned_user_gets_zero_overview_counts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        Review::factory()->create(['location_id' => $location->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $overview = new Overview;
        $overview->mount();
        $data = $overview->overviewData();

        $this->assertSame([], $overview->locationOptions());
        $this->assertSame(0, $data['stats']['canonical_total_reviews']);
        $this->assertCount(0, $data['locations']);
    }
}
