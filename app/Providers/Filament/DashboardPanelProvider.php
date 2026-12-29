<?php

namespace App\Providers\Filament;

use App\Constants\AnnouncementPlacement;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Navigation\CustomerNavigation;
use App\Filament\Dashboard\Pages\CreateWorkspace;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\TenantSettings;
use App\Filament\Dashboard\Pages\TwoFactorAuth\TwoFactorAuth;
use App\Http\Middleware\RememberSelectedLocation;
use App\Http\Middleware\UpdateUserLastSeenAt;
use App\Livewire\AddressForm;
use App\Models\Tenant;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Jeffgreco13\FilamentBreezy\BreezyCore;

class DashboardPanelProvider extends PanelProvider
{
    /**
     * Teal action palette scoped to the customer dashboard.
     *
     * Filament uses 400/300 for light-mode primary buttons and 600/500 for
     * dark-mode primary buttons. The repeated 400/600 base and lighter 300/500
     * hover values keep both modes on the same accessible teal action family.
     *
     * @var array<int, string>
     */
    public const PRIMARY_PALETTE = [
        50 => '#ecfffc',
        100 => '#cffff8',
        200 => '#9ffff0',
        300 => '#5cf8e5',
        400 => '#00c9b5',
        500 => '#16e7d4',
        600 => '#00c9b5',
        700 => '#007b70',
        800 => '#00615a',
        900 => '#064b47',
        950 => '#00302d',
    ];

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('dashboard')
            ->path('dashboard')
            ->colors([
                'primary' => self::PRIMARY_PALETTE,
            ])
            ->maxContentWidth(Width::SevenExtraLarge)
            ->homeUrl(fn (): ?string => CustomerNavigation::homeUrl())
            ->userMenuItems([
                Action::make('admin-panel')
                    ->label(__('Admin Panel'))
                    ->visible(
                        fn () => auth()->user()->isAdmin()
                    )
                    ->url(fn () => route('filament.admin.pages.dashboard'))
                    ->icon('heroicon-s-cog-8-tooth'),
                Action::make('growth-report')
                    ->label(__('My Business Growth Report'))
                    ->visible(fn () => app(ProspectReportAccessService::class)->claimed(auth()->user())->isNotEmpty())
                    ->url(fn () => route('prospect-reports.mine'))
                    ->icon('heroicon-s-chart-bar'),
                Action::make('workspace-settings')
                    ->label(__('Workspace Settings'))
                    ->visible(
                        function () {
                            $tenantPermissionService = app(TenantPermissionService::class);

                            return $tenantPermissionService->tenantUserHasPermissionTo(
                                Filament::getTenant(),
                                auth()->user(),
                                TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS
                            );
                        }
                    )
                    ->icon('heroicon-s-cog-8-tooth')
                    ->url(fn () => TenantSettings::getUrl()),
                Action::make('two-factor-auth')
                    ->label(__('2-Factor Authentication'))
                    ->visible(
                        fn () => config('app.two_factor_auth_enabled')
                    )
                    ->url(fn () => TwoFactorAuth::getUrl())
                    ->icon('heroicon-s-lock-closed'),
            ])
            ->discoverResources(in: app_path('Filament/Dashboard/Resources'), for: 'App\\Filament\\Dashboard\\Resources')
            ->discoverPages(in: app_path('Filament/Dashboard/Pages'), for: 'App\\Filament\\Dashboard\\Pages')
            ->pages([
                Dashboard::class,
                CreateWorkspace::class,
            ])
            ->favicon(asset('images/favicon.ico'))
            ->viteTheme('resources/css/filament/dashboard/theme.css')
            ->discoverWidgets(in: app_path('Filament/Dashboard/Widgets'), for: 'App\\Filament\\Dashboard\\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                UpdateUserLastSeenAt::class,
            ])
            ->tenantMiddleware([
                RememberSelectedLocation::class,
            ])
            ->renderHook('panels::head.start', function () {
                return view('components.layouts.partials.analytics');
            })
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => CustomerNavigation::build($builder))
            // Business selector and notifications: in the header, or as a full-width row on phones.
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Filament::getTenant() ? view('filament.dashboard.location.partials.header')->render() : ''
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn (): string => Filament::getTenant()
                    ? view('filament.dashboard.location.partials.selector', ['id' => 'business-list-mobile', 'class' => 'md:hidden pt-4'])->render()
                    : ''
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): string => view('filament.dashboard.support.open-active-group')->render()
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => Blade::render("@livewire('announcement.view', ['placement' => '".AnnouncementPlacement::USER_DASHBOARD->value."'])")
            )
            ->authMiddleware([
                Authenticate::class,
            ])->plugins([
                BreezyCore::make()
                    ->myProfile(
                        shouldRegisterUserMenu: true, // Sets the 'account' link in the panel User Menu (default = true)
                        shouldRegisterNavigation: false, // Adds a main navigation item for the My Profile page (default = false)
                        hasAvatars: false, // Enables the avatar upload form component (default = false)
                        slug: 'my-profile' // Sets the slug for the profile page (default = 'my-profile')
                    )
                    ->myProfileComponents([
                        AddressForm::class,
                    ]),
            ])
            ->tenantMenuItems([
                Action::make('create')
                    ->label(__('New Workspace'))
                    ->url(fn () => CreateWorkspace::getUrl())
                    ->icon('heroicon-o-plus-circle')
                    ->visible(fn () => config('app.allow_user_to_create_tenants_from_dashboard', false)),
            ])
            ->tenantMenu()
            ->tenant(Tenant::class, 'uuid');
    }
}
