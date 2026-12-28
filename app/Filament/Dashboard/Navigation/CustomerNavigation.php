<?php

namespace App\Filament\Dashboard\Navigation;

use App\Filament\Dashboard\Pages\ContentManager;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\BusinessProfile;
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
use App\Services\LocationContext;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

/** The customer sidebar: every feature is one click away for the selected business. */
class CustomerNavigation
{
    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $tenant = Filament::getTenant();
        $location = $tenant ? app(LocationContext::class)->current(auth()->user(), $tenant) : null;

        $page = fn (string $class, string $label, string $icon): array => $location === null ? [] : [
            NavigationItem::make(__($label))
                ->icon($icon)
                ->url(fn (): string => $class::getUrl(['location' => $location->id]))
                ->isActiveWhen(fn (): bool => request()->routeIs($class::getRouteName()) && (int) request()->route('location') === $location->id),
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

        $groups = [
            null => $location === null ? [] : $page(Overview::class, 'Overview', 'heroicon-o-home'),
            'Growth' => [
                ...$page(GrowthOpportunities::class, 'Growth Opportunities', 'heroicon-o-light-bulb'),
                ...$page(KeywordResearch::class, 'Keyword Research', 'heroicon-o-magnifying-glass'),
                ...$page(MapRankings::class, 'Google Maps Rankings', 'heroicon-o-map'),
                ...$page(Competitors::class, 'Competitors', 'heroicon-o-building-storefront'),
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
            'Management' => [
                NavigationItem::make(__('Businesses & Locations'))
                    ->icon('heroicon-o-map-pin')
                    ->url(fn (): string => Dashboard::getUrl())
                    ->isActiveWhen(fn (): bool => request()->routeIs(Dashboard::getRouteName())),
                ...$owned(TenantSettings::class, 'Settings'),
                ...$owned(Users::class),
                ...$owned(InvitationResource::class),
                ...$owned(TeamResource::class),
                ...$owned(RoleResource::class),
                ...$owned(SubscriptionResource::class, 'Subscription'),
                ...$owned(OrderResource::class),
                ...$owned(TransactionResource::class),
                ...$owned(ReferralResource::class),
            ],
        ];

        foreach ($groups as $label => $items) {
            if ($items === []) {
                continue;
            }
            $builder = $label === '' ? $builder->items($items)
                : $builder->group(NavigationGroup::make(__($label))->items($items)->collapsible(false));
        }

        return $builder;
    }
}
