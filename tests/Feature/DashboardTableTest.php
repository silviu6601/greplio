<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\GrowthOpportunities;
use App\Filament\Dashboard\Pages\Location\KeywordResearch;
use App\Filament\Dashboard\Pages\ProfileGuard;
use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Models\BusinessReview;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\User;
use App\Services\Prospects\ReviewThemeService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** The shared table behaviour: search, filters, sorting, paging, actions and tenant scope. */
class DashboardTableTest extends FeatureTest
{
    public function test_reviews_can_be_searched_filtered_sorted_and_paged(): void
    {
        [$user, $location] = $this->workspace();
        $reviews = collect(range(1, 12))->map(fn (int $i): BusinessReview => $this->review($location, $i, ['rating' => $i === 12 ? 1 : 5, 'review_created_at' => now()->subDays($i)]));

        $page = Livewire::actingAs($user)->test(ReviewCenter::class, ['location' => $location->id]);
        $page->assertCanSeeTableRecords($reviews->take(10))->assertCanNotSeeTableRecords($reviews->skip(10));
        $page->call('gotoPage', 2)->assertCanSeeTableRecords($reviews->skip(10));
        $page->searchTable('Review number 7.')->assertCanSeeTableRecords([$reviews[6]])->assertCanNotSeeTableRecords([$reviews[0]]);
        $page->searchTable('')->filterTable('rating', 1)->assertCanSeeTableRecords([$reviews[11]])->assertCanNotSeeTableRecords([$reviews[0]]);
        $page->resetTableFilters()->sortTable('rating')->assertCanSeeTableRecords([$reviews[11]]);
    }

    public function test_a_review_of_another_business_is_never_listed(): void
    {
        [$user, $location] = $this->workspace();
        [, $other] = $this->workspace();
        $theirs = $this->review($other, 1);

        $this->actingAs($user);
        Filament::setTenant($location->tenant);
        Livewire::test(ReviewCenter::class, ['location' => $location->id])->assertCanNotSeeTableRecords([$theirs]);
    }

    public function test_protection_findings_can_be_filtered_and_resolved(): void
    {
        [$user, $location] = $this->workspace();
        $scan = $location->profileGuardScans()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'status' => 'completed', 'trigger_type' => 'manual', 'risk_level' => 'medium',
            'findings' => [['type' => 'phone', 'title' => 'Phone format', 'severity' => 'high'], ['type' => 'hours', 'title' => 'Hours missing', 'severity' => 'low']],
            'resolutions' => [],
        ]);

        Livewire::actingAs($user)->test(ProfileGuard::class, ['location' => $location->id])
            ->assertSee('Phone format')->assertSee('Hours missing')
            ->filterTable('severity', 'high')->assertSee('Phone format')->assertDontSee('Hours missing')
            ->callTableAction('resolve', 'phone');

        $this->assertSame('resolved', $scan->refresh()->resolutions['phone']['status']);
    }

    public function test_tables_without_records_say_so(): void
    {
        [$user, $location] = $this->workspace();

        Livewire::actingAs($user)->test(KeywordResearch::class, ['location' => $location->id])->assertDontSee('No matches');
        Livewire::actingAs($user)->test(ReviewCenter::class, ['location' => $location->id])->assertSee('No reviews to show')->assertDontSee('No matches')
            ->searchTable('nothing has this text')->assertSee('No matches')->assertDontSee('No reviews to show');
        Livewire::actingAs($user)->test(Dashboard::class)->searchTable('nothing has this name')->assertSee('No matches')->assertSee('Clear them to see everything');
    }

    public function test_opening_reviews_and_using_the_table_never_calls_the_paid_theme_analysis(): void
    {
        [$user, $location] = $this->workspace();
        $this->review($location, 1);
        $this->mock(ReviewThemeService::class)->shouldNotReceive('analyze');

        Livewire::actingAs($user)->test(ReviewCenter::class, ['location' => $location->id])
            ->assertSee('Find recurring themes')->searchTable('Review')->sortTable('rating');
    }

    public function test_themes_are_analysed_once_when_asked_and_then_reused(): void
    {
        [$user, $location] = $this->workspace();
        $this->review($location, 1);
        $this->mock(ReviewThemeService::class)->shouldReceive('analyze')->once()
            ->andReturn(['status' => 'available', 'themes' => [['theme' => 'Parking', 'sentiment' => 'complaint', 'mentions' => 1, 'recurring' => false, 'excerpt' => null, 'latest_date' => null, 'average_rating' => null, 'review_refs' => []]], 'recommendations' => []]);

        $page = Livewire::actingAs($user)->test(ReviewCenter::class, ['location' => $location->id])->call('analyzeThemes')->assertSee('Parking');
        $page->call('analyzeThemes')->assertDontSee('Find recurring themes');
    }

    public function test_a_next_action_on_a_later_page_still_opens_its_details(): void
    {
        [$user, $location] = $this->workspace();
        $opportunities = collect(range(1, 12))->map(fn (int $i): GrowthOpportunity => GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'scope_key' => 'location:'.$location->id, 'business_key' => 'b',
            'opportunity_key' => "k{$i}", 'type' => 'unconfirmed_service', 'title' => "Opportunity {$i}", 'summary' => 's', 'priority' => 'low', 'evidence' => ['monitor' => ['state' => 'suggested']], 'score' => 100 - $i, 'score_breakdown' => [], 'detected_at' => now(),
        ]));

        Livewire::actingAs($user)->test(GrowthOpportunities::class, ['location' => $location->id])
            ->mountAction('reviewOpportunity', ['id' => $opportunities->last()->id])
            ->assertMountedActionModalSee('Why it matters')->assertMountedActionModalSee('Opportunity 12');
    }

    /** @return array{0: User, 1: Location} */
    private function workspace(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$user, $location];
    }

    /** @param array<string, mixed> $values */
    private function review(Location $location, int $number, array $values = []): BusinessReview
    {
        return BusinessReview::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'provider' => 'bundle_social',
            'external_review_id' => $location->id.'-'.$number, 'rating' => 5, 'text' => "Review number {$number}.", ...$values,
        ]);
    }
}
