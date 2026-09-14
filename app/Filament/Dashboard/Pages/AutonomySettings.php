<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\GreplioAutonomyPolicy;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 10A — Autonomy Settings.
 *
 * One plain-language surface for "what Greplio may do automatically".
 * Conservative defaults; enabling external auto-execution requires explicit
 * confirmation and records a policy change in the Trust Record.
 */
class AutonomySettings extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'autonomy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.dashboard.pages.autonomy-settings';

    public string $reviewGrowthMode = GreplioAutonomyMode::APPROVAL_REQUIRED;

    public string $googlePostMode = GreplioAutonomyMode::APPROVAL_REQUIRED;

    public int $dailyReviewRequests = 200;

    public int $weeklyReviewRequests = 1000;

    public int $weeklyGooglePosts = 7;

    public bool $paused = false;

    /** @var array<int, array<string, mixed>> */
    public array $locationOverrides = [];

    public bool $confirmedExternalAutonomy = false;

    public static function getNavigationLabel(): string
    {
        return __('Autonomy');
    }

    public function getTitle(): string
    {
        return __('Autonomy');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Choose what Greplio may do automatically. Review replies and profile changes always require your approval.'));
    }

    public function mount(): void
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return;
        }

        $policy = app(GreplioAutonomyPolicyService::class);
        $send = $policy->effectivePolicy($tenant, null, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);
        $post = $policy->effectivePolicy($tenant, null, GreplioActionType::GOOGLE_POST_PUBLICATION);
        $defaults = config('services.greplio.autonomy.default_limits', []);

        $this->reviewGrowthMode = $send['mode'];
        $this->googlePostMode = $post['mode'];
        $this->dailyReviewRequests = (int) ($send['limits']['daily_limit'] ?? $defaults['daily_review_requests'] ?? 200);
        $this->weeklyReviewRequests = (int) ($send['limits']['weekly_limit'] ?? $defaults['weekly_review_requests'] ?? 1000);
        $this->weeklyGooglePosts = (int) ($post['limits']['weekly_limit'] ?? $defaults['weekly_google_posts'] ?? 7);

        $tenantPause = GreplioAutonomyPolicy::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('location_id')
            ->where('mode', GreplioAutonomyMode::PAUSED)
            ->exists();
        $this->paused = $tenantPause;

        $this->locationOverrides = GreplioAutonomyPolicy::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('location_id')
            ->where('mode', '!=', GreplioAutonomyMode::PAUSED)
            ->with('location')
            ->get()
            ->map(fn (GreplioAutonomyPolicy $policy): array => [
                'location_id' => (int) $policy->location_id,
                'review_growth_mode' => (string) $policy->action_type === GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND ? (string) $policy->mode : GreplioAutonomyMode::APPROVAL_REQUIRED,
                'google_post_mode' => (string) $policy->action_type === GreplioActionType::GOOGLE_POST_PUBLICATION ? (string) $policy->mode : GreplioAutonomyMode::APPROVAL_REQUIRED,
            ])
            ->keyBy('location_id')
            ->values()
            ->all();
    }

    public function save(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return;
        }

        $wantsExternalAutonomy = in_array($this->reviewGrowthMode, [GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS], true)
            || in_array($this->googlePostMode, [GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS], true);

        if ($wantsExternalAutonomy && ! $this->confirmedExternalAutonomy) {
            Notification::make()
                ->title(__('Explicit confirmation required'))
                ->body(__('Confirm that you understand Greplio may run review growth sends and Google post publications automatically within the configured limits.'))
                ->danger()
                ->send();

            return;
        }

        $policy = app(GreplioAutonomyPolicyService::class);

        $policy->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => $this->reviewGrowthMode,
            'limits' => [
                'daily_limit' => max(1, $this->dailyReviewRequests),
                'weekly_limit' => max(1, $this->weeklyReviewRequests),
            ],
        ]);

        $policy->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => $this->googlePostMode,
            'limits' => [
                'weekly_limit' => max(1, $this->weeklyGooglePosts),
            ],
        ]);

        if ($this->paused) {
            $policy->setPolicy($tenant, $user, [
                'action_type' => '*',
                'mode' => GreplioAutonomyMode::PAUSED,
            ]);
        } else {
            GreplioAutonomyPolicy::query()
                ->where('tenant_id', $tenant->id)
                ->whereNull('location_id')
                ->where('mode', GreplioAutonomyMode::PAUSED)
                ->delete();
        }

        foreach ($this->locationOverrides as $override) {
            if (blank($override['location_id'] ?? null)) {
                continue;
            }
            $locationId = (int) $override['location_id'];
            $policy->setPolicy($tenant, $user, [
                'location_id' => $locationId,
                'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
                'mode' => $override['review_growth_mode'] ?? GreplioAutonomyMode::APPROVAL_REQUIRED,
            ]);
            $policy->setPolicy($tenant, $user, [
                'location_id' => $locationId,
                'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
                'mode' => $override['google_post_mode'] ?? GreplioAutonomyMode::APPROVAL_REQUIRED,
            ]);
        }

        $this->confirmedExternalAutonomy = false;
        Notification::make()->title(__('Autonomy settings saved'))->success()->send();
    }

    public function addLocationOverride(): void
    {
        $this->locationOverrides[] = [
            'location_id' => null,
            'review_growth_mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
            'google_post_mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function locationOptions(): array
    {
        return LocationScopedDashboardResource::locationOptions();
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        );
    }
}
