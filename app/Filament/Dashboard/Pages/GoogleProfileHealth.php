<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueWorkflowService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Step 35B — the KISS Google Profile Manager.
 *
 * One row per location, one primary task each, three honest customer states
 * (Ready for you / Needs you / Monitoring) and a right-side drawer for the
 * grouped secondary work. Everything is deterministic: no provider call and no
 * AI call happens on render, on a row click or in the drawer.
 */
class GoogleProfileHealth extends Page implements HasActions
{
    use HasPageHelp;
    use InteractsWithActions;

    protected string $pageHelpKey = 'google_profile_health';

    protected string $view = 'filament.dashboard.profile-health.manager';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation';

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return __('Google Profile Health');
    }

    public function getTitle(): string
    {
        return __('Google Profile Health');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Greplio keeps your Google Business Profile accurate, complete and active.'));
    }

    public function canonicalEnabled(): bool
    {
        return app(GoogleProfileManagerProductionService::class)->enabled();
    }

    /**
     * @return array{summary: array<string, int>, locations: array<int, array<string, mixed>>}
     */
    public function board(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return ['summary' => [
                'locations' => 0,
                'need_attention' => 0,
                'ready_for_review' => 0,
                'waiting_verification' => 0,
                'monitoring' => 0,
            ], 'locations' => []];
        }

        return app(ProfileHealthCustomerContract::class)->board($tenant, auth()->user());
    }

    /**
     * Locations whose verified facts have not produced a current plan yet.
     */
    public function pendingPlanCount(): int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return 0;
        }

        return count(app(GoogleProfileManagerProductionService::class)->staleLocationIds($tenant));
    }

    /**
     * Step 36B.1 — the customer only sees a refresh notice while a refresh is
     * genuinely active: a stale plan whose analysis row was touched in the last
     * 30 minutes (queued/processing). A permanently stale plan produces nothing.
     */
    public function refreshingPlanCount(): int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return 0;
        }

        $staleIds = app(GoogleProfileManagerProductionService::class)->staleLocationIds($tenant);

        if ($staleIds === []) {
            return 0;
        }

        return GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $staleIds)
            ->where('updated_at', '>=', now()->subMinutes(30))
            ->distinct()
            ->count('location_id');
    }

    /**
     * Legacy checklist rows (rollback path only).
     *
     * @return Collection<int, array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}>
     */
    public function issues(): Collection
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return collect();
        }

        return app(GoogleProfileHealthService::class)->issuesForTenant((int) $tenant->getKey(), auth()->user(), $tenant);
    }

    public function createGooglePostUrl(): string
    {
        return GooglePostResource::getUrl('create', panel: 'dashboard');
    }

    /**
     * @return array<int, Action>
     */
    public function getHeaderActions(): array
    {
        return [];
    }

    public static function locationDetailsAction(string $name = 'locationDetails'): Action
    {
        return Action::make($name)
            ->label(__('Details'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (array $arguments): string => self::locationFromArguments($arguments)?->name ?? __('Location'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(function (array $arguments): array {
                $location = self::locationFromArguments($arguments);

                if ($location === null) {
                    return [];
                }

                $primary = app(ProfileHealthCustomerContract::class)->card($location);

                if (($primary['action_label'] ?? null) === null || ($primary['action_url'] ?? null) === null) {
                    return [];
                }

                return [
                    Action::make('primaryAction')
                        ->label((string) $primary['action_label'])
                        ->url((string) $primary['action_url'])
                        ->openUrlInNewTab()
                        ->color('primary'),
                ];
            })
            ->schema(fn (array $arguments): array => ($location = self::locationFromArguments($arguments)) === null
                ? []
                : [
                    View::make('filament.dashboard.profile-health.drawer')
                        ->viewData(fn (): array => app(ProfileHealthCustomerContract::class)->detail($location) + [
                            'location_id' => (int) $location->getKey(),
                        ]),
                ]);
    }

    public static function dismissIssueAction(string $name = 'dismissIssue'): Action
    {
        return Action::make($name)
            ->label(__('Not relevant'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->modalHeading(__('Dismiss this recommendation?'))
            ->modalDescription(__('Greplio stops showing it unless the situation changes.'))
            ->modalSubmitActionLabel(__('Dismiss'))
            ->schema([
                Select::make('reason')
                    ->label(__('Why? (optional)'))
                    ->options([
                        'not_relevant' => __('Not relevant'),
                        'already_handled_elsewhere' => __('Already handled elsewhere'),
                        'not_right_now' => __('Not right now'),
                        'other' => __('Other'),
                    ])
                    ->placeholder(__('No reason needed'))
                    ->native(false),
            ])
            ->action(function (array $arguments, array $data): void {
                $issue = self::issueFromArguments($arguments);

                if ($issue === null) {
                    return;
                }

                app(GoogleProfileHealthIssueWorkflowService::class)->dismiss(
                    $issue,
                    auth()->user(),
                    is_string($data['reason'] ?? null) && $data['reason'] !== '' ? (string) $data['reason'] : 'other',
                );

                Notification::make()->title(__('Dismissed.'))->success()->send();
            });
    }

    public static function markResolvedAction(string $name = 'markResolved'): Action
    {
        return Action::make($name)
            ->label(__('I already did this'))
            ->icon('heroicon-o-check')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('Mark this as done?'))
            ->modalDescription(__('Greplio will confirm it from your next Google profile check.'))
            ->modalSubmitActionLabel(__('Mark as done'))
            ->action(function (array $arguments): void {
                $issue = self::issueFromArguments($arguments);

                if ($issue === null) {
                    return;
                }

                app(GoogleProfileHealthIssueWorkflowService::class)->resolve($issue, auth()->user());

                Notification::make()
                    ->title(__('Waiting for next profile check'))
                    ->body(__('Greplio will verify this from your Google profile.'))
                    ->success()
                    ->send();
            });
    }

    public static function reopenIssueAction(string $name = 'reopenIssue'): Action
    {
        return Action::make($name)
            ->label(__('Bring back'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->action(function (array $arguments): void {
                $issue = self::issueFromArguments($arguments);

                if ($issue === null) {
                    return;
                }

                app(GoogleProfileHealthIssueWorkflowService::class)->reopen($issue, auth()->user());

                Notification::make()->title(__('Reopened.'))->success()->send();
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function issueFromArguments(array $arguments): ?GoogleProfileHealthIssue
    {
        $issueId = (int) ($arguments['issue'] ?? 0);
        $tenant = Filament::getTenant();

        if ($issueId <= 0 || ! $tenant instanceof Tenant) {
            return null;
        }

        return GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->with('location')
            ->whereKey($issueId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function locationFromArguments(array $arguments): ?Location
    {
        $locationId = (int) ($arguments['location'] ?? 0);
        $tenant = Filament::getTenant();

        if ($locationId <= 0 || ! $tenant instanceof Tenant) {
            return null;
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($locationId)
            ->first();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }
}
