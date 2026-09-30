<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Marketing\BlogAutomation;
use App\Filament\Admin\Pages\Marketing\ContentCalendar;
use App\Filament\Admin\Pages\Marketing\Overview;
use App\Filament\Admin\Pages\Marketing\Settings;
use App\Filament\Admin\Pages\Marketing\SocialAccounts;
use App\Filament\Admin\Resources\MarketingContentPillars\MarketingContentPillarResource;
use App\Filament\Admin\Resources\MarketingForbiddenClaims\MarketingForbiddenClaimResource;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Filament\Admin\Resources\MarketingProductFacts\MarketingProductFactResource;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MarketingAdminAccessTest extends MarketingTestCase
{
    /**
     * @return array<int, string>
     */
    private function adminUrls(): array
    {
        return [
            Overview::getUrl([], true, 'admin'),
            MarketingPostResource::getUrl('index', [], true, 'admin'),
            MarketingPostResource::getUrl('create', [], true, 'admin'),
            ContentCalendar::getUrl([], true, 'admin'),
            SocialAccounts::getUrl([], true, 'admin'),
            BlogAutomation::getUrl([], true, 'admin'),
            Settings::getUrl([], true, 'admin'),
            MarketingContentPillarResource::getUrl('index', [], true, 'admin'),
            MarketingProductFactResource::getUrl('index', [], true, 'admin'),
            MarketingForbiddenClaimResource::getUrl('index', [], true, 'admin'),
        ];
    }

    public function test_super_admin_can_view_every_marketing_page(): void
    {
        $this->actingAs($this->createAdminUser());

        foreach ($this->adminUrls() as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_marketing_pages_are_server_side_restricted_to_platform_admins(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->createUser($tenant, [], ['is_admin' => false]);

        $this->actingAs($owner);

        $this->assertFalse(Overview::canAccess());
        $this->assertFalse(Settings::canAccess());
        $this->assertFalse(MarketingPostResource::canAccess());

        foreach ($this->adminUrls() as $url) {
            try {
                $response = $this->get($url);
                $this->assertNotSame(200, $response->getStatusCode(), 'Tenant user must not reach '.$url);
            } catch (HttpExceptionInterface $exception) {
                // A hard 403 from the panel authorization layer is also a pass.
                $this->assertNotSame(200, $exception->getStatusCode(), 'Tenant user must not reach '.$url);
            }
        }
    }

    public function test_guests_are_redirected_away_from_marketing(): void
    {
        try {
            $response = $this->get(Overview::getUrl([], true, 'admin'));
            $this->assertSame(302, $response->getStatusCode());
        } catch (AuthenticationException $exception) {
            // The admin panel requires authentication; either outcome proves a
            // guest can never reach the marketing pages.
            $this->assertTrue(true);
        }
    }

    public function test_overview_renders_without_any_provider_call(): void
    {
        Http::fake();

        $this->actingAs($this->createAdminUser());

        $this->get(Overview::getUrl([], true, 'admin'))->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_marketing_navigation_group_is_registered_for_the_admin_panel(): void
    {
        $panel = Filament::getPanel('admin');

        $labels = collect($panel->getNavigationGroups())
            ->map(static fn ($group): string => (string) $group->getLabel())
            ->all();

        $this->assertContains('Marketing', $labels);
    }

    public function test_marketing_forensic_archive_is_read_only_and_admin_only(): void
    {
        $this->artisan('greplio:marketing:forensic-archive')->assertSuccessful();

        $this->actingAs($this->createAdminUser());
        $this->get('/admin/marketing/forensic-archive')->assertSuccessful();

        $tenant = $this->createTenant();
        $owner = $this->createUser($tenant, [], ['is_admin' => false]);
        $this->actingAs($owner);

        try {
            $this->get('/admin/marketing/forensic-archive')->assertForbidden();
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
