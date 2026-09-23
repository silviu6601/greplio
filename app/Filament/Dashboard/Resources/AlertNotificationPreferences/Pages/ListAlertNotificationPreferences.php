<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\MobileAppNotificationsGuide;
use App\Filament\Dashboard\Widgets\NotificationCategoryMatrixWidget;
use App\Filament\Dashboard\Widgets\NotificationCenterGuide;
use App\Filament\Dashboard\Widgets\NotificationChannelsWidget;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;

class ListAlertNotificationPreferences extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notification_preferences';

    protected static string $resource = AlertNotificationPreferenceResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Choose what your team hears about and where Greplio reaches them.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDefaults')
                ->label(__('Use recommended defaults'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->tooltip(__('Create sensible in-app notification preferences for this workspace.'))
                ->visible(fn (): bool => self::canManagePreferences())
                ->requiresConfirmation()
                ->modalHeading(__('Use recommended notification defaults?'))
                ->modalDescription(__('Important approvals and customer problems will reach you without notifying you about every background event. Greplio creates the in-app rules for this workspace and you can change them at any time.'))
                ->modalSubmitActionLabel(__('Create defaults'))
                ->action(function (): void {
                    $tenant = Filament::getTenant();

                    if ($tenant === null) {
                        return;
                    }

                    app(AlertNotificationPreferenceService::class)->createDefaultInAppPreferences($tenant);

                    Notification::make()
                        ->title(__('Notification preferences configured'))
                        ->success()
                        ->send();
                }),
            Action::make('workingHours')
                ->label(__('Working Hours'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->tooltip(__('Set the hours Greplio uses to time notifications for each person.'))
                ->url(fn (): string => StaffWorkingScheduleResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()))
                ->visible(fn (): bool => self::canManagePreferences()),
            self::notificationDestinationsAction(),
            /* Step 37C — the 34 granular rules moved behind their own screen. */
            Action::make('advancedRules')
                ->label(__('Advanced notification rules'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->url(fn (): string => AlertNotificationPreferenceResource::getUrl('advanced', [], true, 'dashboard', tenant: Filament::getTenant())),
        ];
    }

    /**
     * Step 32A — Slack and Microsoft Teams webhooks moved out of Review Request
     * Sending Settings and into the notification workflow they belong to. The
     * persisted configuration stays on the same tenant setting model, and the
     * stored webhook URLs are never rendered again after saving.
     */
    public static function notificationDestinationsAction(): Action
    {
        return Action::make('notificationDestinations')
            ->label(__('Slack & Teams'))
            ->icon('heroicon-o-bell-alert')
            ->color('gray')
            ->tooltip(__('Connect Slack or Microsoft Teams so Greplio can post safe notification summaries there.'))
            ->visible(fn (): bool => self::canManagePreferences() || ReviewRequestSendingSettingResource::canAccess())
            ->modalHeading(__('Slack and Microsoft Teams'))
            ->modalDescription(__('Webhook URLs are stored encrypted and are never shown again after saving.'))
            ->modalSubmitActionLabel(__('Save webhooks'))
            ->fillForm(fn (): array => self::notificationDestinationState())
            ->schema([
                Grid::make(2)->schema([
                    Toggle::make('slack_enabled')
                        ->label(__('Slack Enabled')),
                    Placeholder::make('slack_status')
                        ->label(__('Slack Status'))
                        ->content(fn (): string => self::slackDestinationStatus()),
                    TextInput::make('slack_webhook_url_encrypted')
                        ->label(__('Slack webhook URL'))
                        ->placeholder(fn (): string => filled(self::sendingSetting()?->slack_webhook_url_encrypted) ? '•••••••• saved' : 'https://hooks.slack.com/services/...')
                        ->password()
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->helperText(__('Paste the incoming webhook URL from Slack. Leave blank to keep the saved webhook.'))
                        ->columnSpanFull(),
                    Toggle::make('teams_enabled')
                        ->label(__('Teams Enabled')),
                    Placeholder::make('teams_status')
                        ->label(__('Teams Status'))
                        ->content(fn (): string => self::teamsDestinationStatus()),
                    TextInput::make('teams_webhook_url_encrypted')
                        ->label(__('Teams webhook URL'))
                        ->placeholder(fn (): string => filled(self::sendingSetting()?->teams_webhook_url_encrypted) ? '•••••••• saved' : 'https://...')
                        ->password()
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->helperText(__('Paste the incoming webhook URL from Microsoft Teams. Leave blank to keep the saved webhook.'))
                        ->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data): void {
                $tenant = Filament::getTenant();

                if ($tenant === null) {
                    return;
                }

                $setting = ReviewRequestSendingSetting::query()->firstOrNew(['tenant_id' => $tenant->getKey()]);
                $setting->slack_enabled = (bool) ($data['slack_enabled'] ?? false);
                $setting->teams_enabled = (bool) ($data['teams_enabled'] ?? false);

                foreach (['slack_webhook_url_encrypted', 'teams_webhook_url_encrypted'] as $field) {
                    if (filled($data[$field] ?? null)) {
                        $setting->{$field} = $data[$field];
                    }
                }

                $setting->save();

                Notification::make()
                    ->title(__('Notification destinations saved'))
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array{slack_enabled: bool, teams_enabled: bool}
     */
    private static function notificationDestinationState(): array
    {
        $setting = self::sendingSetting();

        return [
            'slack_enabled' => (bool) $setting?->slack_enabled,
            'teams_enabled' => (bool) $setting?->teams_enabled,
        ];
    }

    private static function slackDestinationStatus(): string
    {
        $setting = self::sendingSetting();

        return (bool) $setting?->slack_enabled && filled($setting?->slack_webhook_url_encrypted)
            ? __('Slack configured')
            : __('Slack missing');
    }

    private static function teamsDestinationStatus(): string
    {
        $setting = self::sendingSetting();

        return (bool) $setting?->teams_enabled && filled($setting?->teams_webhook_url_encrypted)
            ? __('Teams configured')
            : __('Teams missing');
    }

    private static function sendingSetting(): ?ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->first();
    }

    private static function canManagePreferences(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        );
    }

    /**
     * @return array<int, class-string>
     */
    public function getHeaderWidgets(): array
    {
        return [
            NotificationCategoryMatrixWidget::class,
            NotificationChannelsWidget::class,
            MobileAppNotificationsGuide::class,
            NotificationCenterGuide::class,
        ];
    }

    /**
     * Step 37C — the customer screen ends after the category matrix, channel
     * cards, mobile and browser sections. The 34 granular rules live on their
     * own "Advanced notification rules" page instead of below this view.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }
}
