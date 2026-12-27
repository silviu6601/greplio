<?php

namespace App\Services\GrowthReport;

/**
 * How wide the map for a business should be. Decided from what the business is, before any ranking
 * is looked at, so that a radius is never picked for the picture it gives.
 */
class GeographicScope
{
    /**
     * @param  array<int, string>  $additional  additional categories on the listing
     * @return array{type: string, radius: int, wider: int, reason: string}
     */
    public static function for(string $primary, array $additional = [], string $name = ''): array
    {
        $type = self::type($primary);
        // A business whose name says what it is, and lists that category too, is measured as that.
        foreach ($additional as $category) {
            $named = self::type((string) $category);
            if ($named !== null && $named !== $type && preg_match(config("growth_geography.types.{$named}.pattern"), $name) === 1) {
                $type = $named;
                break;
            }
        }

        return self::of($type);
    }

    /**
     * A catering search is delivered, so it is measured further than the dining room draws from.
     *
     * @param  array{type: string, radius: int, wider: int, reason: string}  $scope
     * @return array{type: string, radius: int, wider: int, reason: string}
     */
    public static function forSearch(array $scope, string $keyword): array
    {
        return preg_match(config('growth_geography.types.catering.pattern'), $keyword) === 1 ? self::of('catering') : $scope;
    }

    private static function type(string $category): ?string
    {
        foreach ((array) config('growth_geography.types') as $type => $rule) {
            if (preg_match($rule['pattern'], $category) === 1) {
                return $type;
            }
        }

        return null;
    }

    /** @return array{type: string, radius: int, wider: int, reason: string} */
    private static function of(?string $type): array
    {
        $rule = $type === null ? config('growth_geography.default') : config("growth_geography.types.{$type}");

        return ['type' => $type ?? 'default', 'radius' => $rule['radius'], 'wider' => $rule['wider'], 'reason' => $rule['reason']];
    }
}
