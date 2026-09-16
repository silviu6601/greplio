<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

class ReviewsPageHeaderRegressionTest extends FeatureTest
{
    public function test_reviews_route_resolves_to_review_resource_list_reviews(): void
    {
        $route = Route::getRoutes()->getByName('filament.dashboard.resources.reviews.index');

        $this->assertNotNull($route);
        $this->assertStringStartsWith(ListReviews::class, $route->getAction('uses'));
    }

    public function test_reviews_page_renders_one_header_and_preserves_help_and_table(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Header Regression Office',
            'city' => 'Austin',
            'postal_code' => '78701',
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'A visible review row for the reviews header regression test.',
            'rating' => 5,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $component = Livewire::test(ListReviews::class);
        $html = $component->html();

        $this->assertSame(1, substr_count($html, 'class="fi-header-heading"'));

        preg_match('#<header[^>]*class="[^"]*fi-header[^"]*"[^>]*>(.*?)</header>#s', $html, $matches);

        $this->assertNotEmpty($matches, 'The reviews page must render a Filament page header.');

        $headerHtml = $matches[1];
        $title = 'Reviews & A.I. Suggested Replies';
        $subtitle = 'Review imported Google reviews, use the suggested reply A.I. prepared, and post it to Google yourself.';
        $helpLabel = 'How it works?';

        $this->assertSame(1, substr_count($headerHtml, e($title)), 'The reviews title must appear once in the page header.');
        $this->assertSame(1, substr_count($headerHtml, e($subtitle)), 'The reviews subtitle must appear once in the page header.');
        $this->assertSame(2, substr_count($headerHtml, e($helpLabel)), 'The hidden help modal may duplicate the label, but no extra copies are expected.');
        $this->assertSame(
            1,
            substr_count($headerHtml, "x-on:click=\"\$dispatch('open-modal'"),
            'The visible reviews help trigger must appear once in the page header.'
        );

        $component
            ->assertSee($title)
            ->assertSee($subtitle)
            ->assertSee($helpLabel)
            ->assertSee('Header Regression Office')
            ->assertSee('A visible review row for the reviews header regression test.')
            ->assertSee('Location')
            ->assertSee('Rating')
            ->assertSee('Review')
            ->assertSee('Received')
            ->assertSee('Actions');

        Http::assertNothingSent();
    }

    public function test_reviews_page_keeps_reply_draft_actions(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'draft_text' => 'A suggested reply draft kept available on the reviews page.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('readAndReply', $review)
            ->assertTableActionVisible('view', $review)
            ->assertTableActionVisible('editSuggestedReply', $review)
            ->assertTableActionVisible('copySuggestedReply', $review)
            ->assertTableActionVisible('connectGoogleBusiness', $review)
            ->assertTableActionHidden('postReplyToGoogle', $review);

        Http::assertNothingSent();
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
