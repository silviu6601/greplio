<?php

namespace App\Services\BusinessManager;

use Illuminate\Support\Str;

/**
 * Canonical identity for a service the business may offer.
 *
 * Greplio treats "Water Heater Repair", "Water heater repair" and
 * "water heater repair" as the same service, while preserving the
 * meaningful differences between repair, installation, replacement,
 * maintenance, inspection and emergency service.
 */
final class ServiceIdentity
{
    private function __construct() {}

    /**
     * A stable, case- and whitespace-insensitive key for one service.
     */
    public static function canonical(string $name): string
    {
        return Str::lower((string) preg_replace('/\s+/u', ' ', trim(Str::ascii($name))));
    }

    /**
     * The human-facing display name for one service.
     */
    public static function display(string $name): string
    {
        $name = (string) preg_replace('/\s+/u', ' ', trim($name));

        return Str::title($name);
    }
}
