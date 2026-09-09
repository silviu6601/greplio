<?php

namespace App\Constants;

/**
 * Step 22A — factual first-30-day lifecycle windows.
 *
 * Windows are presentation/communication emphasis only. They never
 * manufacture work; the underlying managers decide what actually needs
 * attention from persisted state.
 */
class GreplioCustomerSuccessWindow
{
    public const DAY_0_1 = 'DAY_0_1';

    public const DAY_2_7 = 'DAY_2_7';

    public const DAY_8_14 = 'DAY_8_14';

    public const DAY_15_30 = 'DAY_15_30';

    public const ESTABLISHED = 'ESTABLISHED';

    /**
     * @return array<int, array{window: string, min_days: int, max_days: int, label: string}>
     */
    public static function windows(): array
    {
        return [
            ['window' => self::DAY_0_1, 'min_days' => 0, 'max_days' => 1, 'label' => 'Day 0–1'],
            ['window' => self::DAY_2_7, 'min_days' => 2, 'max_days' => 7, 'label' => 'Days 2–7'],
            ['window' => self::DAY_8_14, 'min_days' => 8, 'max_days' => 14, 'label' => 'Days 8–14'],
            ['window' => self::DAY_15_30, 'min_days' => 15, 'max_days' => 30, 'label' => 'Days 15–30'],
        ];
    }

    public static function forAgeDays(int $ageDays): string
    {
        foreach (self::windows() as $window) {
            if ($ageDays >= $window['min_days'] && $ageDays <= $window['max_days']) {
                return $window['window'];
            }
        }

        return self::ESTABLISHED;
    }

    public static function label(string $window): string
    {
        if ($window === self::ESTABLISHED) {
            return 'Established';
        }

        foreach (self::windows() as $row) {
            if ($row['window'] === $window) {
                return $row['label'];
            }
        }

        return 'Established';
    }
}
