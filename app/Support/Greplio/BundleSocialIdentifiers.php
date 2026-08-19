<?php

namespace App\Support\Greplio;

final class BundleSocialIdentifiers
{
    public static function looksLikeFakeTeamId(?string $id): bool
    {
        return is_string($id) && preg_match('/^team_\d+$/', $id) === 1;
    }

    public static function looksLikeFakeAccountId(?string $id): bool
    {
        return is_string($id) && preg_match('/^sa_\d+$/', $id) === 1;
    }

    public static function looksLikeFakeChannelId(?string $id): bool
    {
        return is_string($id) && preg_match('/^channel_\d+$/', $id) === 1;
    }
}
