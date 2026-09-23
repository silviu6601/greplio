<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\Notifications\MobileNotificationReadiness;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 37B — one compact, honest channel list instead of a readiness sentence.
 */
class NotificationChannelsWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.notification-channels';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -3;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * @return array<int, array{label: string, state: string, hint: string|null, action: Action|null}>
     */
    public function channels(): array
    {
        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->first();

        $slackConnected = (bool) $setting?->slack_enabled && filled($setting?->slack_webhook_url_encrypted);
        $teamsConnected = (bool) $setting?->teams_enabled && filled($setting?->teams_webhook_url_encrypted);
        $emailReady = (bool) $setting?->email_enabled
            && filled($setting?->smtp_host)
            && filled($setting?->smtp_port)
            && filled($setting?->smtp_username)
            && filled($setting?->smtp_password_encrypted)
            && filled($setting?->from_email);
        /*
         * Step 37C.1 — this card reports this person's real mobile state from the
         * canonical resolver, never the server capability on its own.
         */
        $mobile = app(MobileNotificationReadiness::class)->forUser(Filament::getTenant(), auth()->user());

        return array_values(array_filter([
            [
                'label' => __('In-app'),
                'state' => __('Ready'),
                'hint' => __('Always available inside Greplio.'),
                'action' => null,
            ],
            [
                'label' => __('Email'),
                'state' => $emailReady ? __('Ready') : __('Not configured'),
                'hint' => $emailReady ? null : __('Ask a workspace admin to finish email setup.'),
                'action' => null,
            ],
            [
                'label' => __('Mobile (your device)'),
                'state' => $mobile['label'],
                'hint' => $mobile['hint'],
                'action' => null,
            ],
            [
                'label' => __('Slack'),
                'state' => $slackConnected ? __('Connected') : __('Not connected'),
                'hint' => $slackConnected ? null : __('Connect a Slack webhook from the Slack & Teams button on this page.'),
                'action' => null,
            ],
            [
                'label' => __('Teams'),
                'state' => $teamsConnected ? __('Connected') : __('Not connected'),
                'hint' => $teamsConnected ? null : __('Connect a Microsoft Teams webhook from the Slack & Teams button on this page.'),
                'action' => null,
            ],
        ]));
    }
}
