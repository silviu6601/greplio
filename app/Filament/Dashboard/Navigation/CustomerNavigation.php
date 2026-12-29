<?php

namespace App\Filament\Dashboard\Navigation;

use App\Filament\Dashboard\Pages\BusinessNeeded;
use App\Filament\Dashboard\Pages\ContentManager;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\BusinessProfile;
use App\Filament\Dashboard\Pages\Location\BusinessTwin;
use App\Filament\Dashboard\Pages\Location\Categories;
use App\Filament\Dashboard\Pages\Location\Competitors;
use App\Filament\Dashboard\Pages\Location\GrowthOpportunities;
use App\Filament\Dashboard\Pages\Location\KeywordResearch;
use App\Filament\Dashboard\Pages\Location\MapRankings;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Filament\Dashboard\Pages\Location\Performance;
use App\Filament\Dashboard\Pages\Location\PhotosMedia;
use App\Filament\Dashboard\Pages\Location\Products;
use App\Filament\Dashboard\Pages\Location\Reports;
use App\Filament\Dashboard\Pages\Location\Services;
use App\Filament\Dashboard\Pages\ProfileGuard;
use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Filament\Dashboard\Pages\ReviewGrowth;
use App\Filament\Dashboard\Pages\TenantSettings;
use App\Filament\Dashboard\Pages\Users;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\Referrals\ReferralResource;
use App\Filament\Dashboard\Resources\Roles\RoleResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Teams\TeamResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Services\LocationAccessService;
use App\Services\LocationContext;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Str;

/** The customer sidebar, scoped to the selected business. Only account management starts folded. */
class CustomerNavigation
{
    /** The selected business's Home, or the list of businesses when there is none yet. */
    public static function homeUrl(): ?string
    {
        $tenant = Filament::getTenant();
        if ($tenant === null || auth()->user() === null) {
            return null;
        }
        $location = app(LocationContext::class)->current(auth()->user(), $tenant);

        return $location ? Overview::getUrl(['location' => $location->id]) : Dashboard::getUrl();
    }

    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $tenant = Filament::getTenant();
        $location = $tenant ? app(LocationContext::class)->current(auth()->user(), $tenant) : null;

        $page = fn (string $class, string $label, string $icon): array => [
            NavigationItem::make(__($label))
                ->icon($icon)
                ->url(fn (): string => $location === null
                    ? BusinessNeeded::getUrl(['feature' => Str::slug($label)])
                    : $class::getUrl(['location' => $location->id]))
                ->isActiveWhen(fn (): bool => $location === null
                    ? request()->routeIs(BusinessNeeded::getRouteName()) && request()->route('feature') === Str::slug($label)
                    : request()->routeIs($class::getRouteName()) && (int) request()->route('location') === $location->id),
        ];
        $owned = function (string $class, ?string $label = null): array {
            if (! $class::shouldRegisterNavigation() || ! $class::canAccess()) {
                return [];
            }

            return array_map(
                fn (NavigationItem $item): NavigationItem => $label === null ? $item->group(null) : $item->group(null)->label(__($label)),
                $class::getNavigationItems(),
            );
        };

        $home = $page(Overview::class, 'Home', 'heroicon-o-home');
        $businesses = [NavigationItem::make(__('Businesses & Locations'))
            ->icon('heroicon-o-map-pin')
            ->url(fn (): string => Dashboard::getUrl())
            ->isActiveWhen(fn (): bool => request()->routeIs(Dashboard::getRouteName()))];

        $groups = [
            'Main' => [...$home, ...$businesses],
            'Growth' => [
                ...$page(GrowthOpportunities::class, 'Growth Opportunities', 'heroicon-o-light-bulb'),
                ...$page(KeywordResearch::class, 'Keyword Research', 'heroicon-o-magnifying-glass'),
                ...$page(Competitors::class, 'Competitor Intelligence', 'heroicon-o-building-storefront'),
                ...$page(MapRankings::class, 'Google Maps Rankings', 'heroicon-o-map'),
            ],
            'Google Profile' => [
                ...$page(BusinessProfile::class, 'Business Profile', 'heroicon-o-identification'),
                ...$page(Categories::class, 'Categories', 'heroicon-o-tag'),
                ...$page(Services::class, 'Services', 'heroicon-o-wrench-screwdriver'),
                ...$page(Products::class, 'Products', 'heroicon-o-shopping-bag'),
            ],
            'Reputation' => [
                ...$page(ReviewCenter::class, 'Reviews', 'heroicon-o-star'),
                ...$page(ReviewGrowth::class, 'Get More Reviews', 'heroicon-o-qr-code'),
            ],
            'Content' => [
                ...$page(ContentManager::class, 'Posts & Calendar', 'heroicon-o-calendar-days'),
                ...$page(PhotosMedia::class, 'Photos & Media', 'heroicon-o-photo'),
            ],
            'Monitoring' => [
                ...$page(ProfileGuard::class, 'Profile Protection', 'heroicon-o-shield-check'),
                ...$page(Performance::class, 'Performance', 'heroicon-o-chart-bar'),
                ...$page(Reports::class, 'Reports', 'heroicon-o-document-text'),
            ],
            // Asked once per request: the sidebar is built more than once.
            'Advanced' => $location === null || once(fn (): bool => app(LocationAccessService::class)->canManage(auth()->user(), $location->setRelation('tenant', $tenant)))
                ? $page(BusinessTwin::class, 'Business Twin', 'heroicon-o-circle-stack') : [],
            'Management' => [
                ...$owned(Users::class, 'Members'),
                ...$owned(InvitationResource::class),
                ...$owned(SubscriptionResource::class, 'Subscriptions'),
                ...$owned(TransactionResource::class, 'Payments'),
                // Settings keeps itself out of Filament's own menu, so it is added here for those allowed.
                ...(TenantSettings::canAccess() ? [
                    NavigationItem::make(__('Settings'))
                        ->icon('heroicon-o-cog-6-tooth')
                        ->url(fn (): string => TenantSettings::getUrl())
                        ->isActiveWhen(fn (): bool => request()->routeIs(TenantSettings::getRouteName())),
                ] : []),
                ...$owned(TeamResource::class),
                ...$owned(RoleResource::class),
                ...$owned(OrderResource::class),
                ...$owned(ReferralResource::class),
            ],
        ];

        // Until a business is connected there is one thing to do, plus the account itself.
        if ($location === null) {
            $groups = ['Main' => [NavigationItem::make(__('Home'))->icon('heroicon-o-home')
                ->url(fn (): string => Dashboard::getUrl())
                ->isActiveWhen(fn (): bool => request()->routeIs(Dashboard::getRouteName()))]] + array_intersect_key($groups, ['Management' => true]);
        }

        foreach ($groups as $label => $items) {
            if ($items === []) {
                continue;
            }
            $builder = $builder->group(NavigationGroup::make(__($label))->items($items)
                // Only diagnostics and account management start folded.
                ->collapsed(in_array($label, ['Advanced', 'Management'], true)));
        }

        return $builder;
    }
}
