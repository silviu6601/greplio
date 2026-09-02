<?php

namespace App\Constants;

class AlertNotificationChannel
{
    public const IN_APP = 'in_app';

    public const EMAIL = 'email';

    public const WEB_PUSH = 'web_push';

    public const NTFY = 'ntfy';

    public const FIREBASE_PUSH = 'firebase_push';

    public const TELEGRAM = 'telegram';

    public const WHATSAPP = 'whatsapp';

    public const SMS = 'sms';

    public const SLACK = 'slack';

    public const TEAMS = 'teams';

    public const MICROSOFT_TEAMS = self::TEAMS;

    public const DISCORD = 'discord';

    public const CUSTOM_WEBHOOK = 'custom_webhook';

    public const CHANNELS = [
        self::IN_APP,
        self::EMAIL,
        self::WEB_PUSH,
        self::NTFY,
        self::FIREBASE_PUSH,
        self::TELEGRAM,
        self::WHATSAPP,
        self::SMS,
        self::SLACK,
        self::TEAMS,
        self::DISCORD,
        self::CUSTOM_WEBHOOK,
    ];

    public const EXTERNAL_CHANNELS = [
        self::EMAIL,
        self::WEB_PUSH,
        self::NTFY,
        self::FIREBASE_PUSH,
        self::TELEGRAM,
        self::WHATSAPP,
        self::SMS,
        self::SLACK,
        self::TEAMS,
        self::DISCORD,
        self::CUSTOM_WEBHOOK,
    ];

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $labels = [
            self::NTFY => __('Mobile App'),
        ];

        return collect(self::CHANNELS)
            ->mapWithKeys(fn (string $channel): array => [$channel => $labels[$channel] ?? __(str($channel)->headline()->toString())])
            ->all();
    }
}
