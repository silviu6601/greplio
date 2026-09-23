<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\AdvancedNotificationRules;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\CreateAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\EditAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Schemas\AlertNotificationPreferenceForm;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Tables\AlertNotificationPreferencesTable;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioNtfySubscription;
use App\Models\ReviewRequestSendingSetting;
use App\Models\User;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AlertNotificationPreferenceResource extends Resource
{
    protected static ?string $model = AlertNotificationPreference::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return AlertNotificationPreferenceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AlertNotificationPreferencesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAlertNotificationPreferences::route('/'),
            'advanced' => AdvancedNotificationRules::route('/advanced-rules'),
            'create' => CreateAlertNotificationPreference::route('/create'),
            'edit' => EditAlertNotificationPreference::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('user')
            ->where('tenant_id', Filament::getTenant()->id)
            ->when(! self::canManageTeamPreferences(), fn (Builder $query): Builder => $query->where('user_id', auth()->id()));
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && auth()->user()->canAccessTenant(Filament::getTenant());
    }

    public static function canCreate(): bool
    {
        return self::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManageTeamPreferences()
            || (int) $record->user_id === (int) auth()->id();
    }

    public static function canDelete(Model $record): bool
    {
        return self::canEdit($record);
    }

    public static function canManageTeamPreferences(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $tenantPermissionService->getTenantUserRoles(Filament::getTenant(), auth()->user()), true)) {
            return true;
        }

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    public static function userOptions(): array
    {
        if (! self::canManageTeamPreferences()) {
            return [];
        }

        return Filament::getTenant()
            ->users()
            ->where('is_blocked', false)
            ->orderBy('name')
            ->pluck('name', 'users.id')
            ->toArray();
    }

    public static function eventOptions(): array
    {
        /*
         * Step 37B — the edit form must stay valid for every preference the
         * product can store. The old curated list omitted legacy event types
         * such as "new_review_detected", so opening an existing preference
         * failed validation before the customer changed anything.
         */
        $options = [];

        foreach (GreplioAlertType::TYPES as $eventType) {
            $options[$eventType] = self::eventOptionLabel($eventType);
        }

        return $options;
    }

    /**
     * Customer-facing wording for a stored event. Legacy/internal events are
     * presented through the category that owns them.
     */
    public static function eventOptionLabel(string $eventType): string
    {
        return CustomerNotificationCategory::eventLabel($eventType);
    }

    public static function channelOptions(): array
    {
        return [
            AlertNotificationChannel::IN_APP => __('In-app'),
            AlertNotificationChannel::EMAIL => __('Email'),
            AlertNotificationChannel::NTFY => __('Mobile App'),
            AlertNotificationChannel::SMS => __('SMS'),
            AlertNotificationChannel::SLACK => __('Slack'),
            AlertNotificationChannel::TEAMS => __('Teams'),
        ];
    }

    public static function selectableChannelOptions(): array
    {
        $baseOptions = collect(self::channelOptions())
            ->except([AlertNotificationChannel::NTFY]);

        if (self::canManageTeamPreferences()) {
            return $baseOptions->all();
        }

        return $baseOptions
            ->filter(fn (string $label, string $channel): bool => match ($channel) {
                AlertNotificationChannel::SLACK => self::slackReady(),
                AlertNotificationChannel::TEAMS => self::teamsReady(),
                default => true,
            })
            ->all();
    }

    public static function canSelectChannel(string $channel): bool
    {
        return array_key_exists($channel, self::selectableChannelOptions());
    }

    public static function emailReadiness(): string
    {
        $setting = self::sendingSetting();

        return $setting?->email_enabled
            && filled($setting->smtp_host)
            && filled($setting->smtp_port)
            && filled($setting->smtp_username)
            && filled($setting->smtp_password_encrypted)
            && filled($setting->from_email)
                ? __('Email configured')
                : __('Email missing');
    }

    public static function smsReadiness(): string
    {
        $setting = self::sendingSetting();

        return $setting?->sms_enabled
            && filled($setting->twilio_account_sid_encrypted)
            && filled($setting->twilio_auth_token_encrypted)
            && (filled($setting->twilio_from_number) || filled($setting->sms_from_number) || filled($setting->twilio_messaging_service_sid_encrypted))
                ? __('SMS configured')
                : __('SMS missing');
    }

    public static function slackReadiness(): string
    {
        return self::slackReady() ? __('Slack configured') : __('Slack missing');
    }

    public static function teamsReadiness(): string
    {
        return self::teamsReady() ? __('Teams configured') : __('Teams missing');
    }

    public static function ntfyReadiness(?int $userId = null): string
    {
        $configured = app(GreplioNtfyProvisioningService::class)->configured();
        $label = $configured ? __('Mobile App ready') : __('Mobile App missing');

        if ($userId !== null) {
            $connected = GreplioNtfySubscription::query()
                ->where('user_id', $userId)
                ->active()
                ->exists();
            $label .= $connected ? ' · '.__('User connected') : ' · '.__('User not connected');
        }

        return $label;
    }

    public static function userPhoneReadiness(?int $userId = null): string
    {
        $user = $userId !== null
            ? User::query()->whereKey($userId)->whereHas('tenants', fn (Builder $query): Builder => $query->where('tenant_id', Filament::getTenant()?->id))->first()
            : auth()->user();

        if (! $user instanceof User || blank($user->phone_number)) {
            return __('User phone missing');
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', (string) $user->phone_number) === 1
            ? __('User phone ready')
            : __('User phone invalid');
    }

    private static function sendingSetting(): ?ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->first();
    }

    private static function slackReady(): bool
    {
        $setting = self::sendingSetting();

        return (bool) $setting?->slack_enabled
            && filled($setting->slack_webhook_url_encrypted);
    }

    private static function teamsReady(): bool
    {
        $setting = self::sendingSetting();

        return (bool) $setting?->teams_enabled
            && filled($setting->teams_webhook_url_encrypted);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Team');
    }

    public static function getNavigationLabel(): string
    {
        return __('Notifications');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Notifications');
    }

    public static function getModelLabel(): string
    {
        return __('Notification');
    }
}
