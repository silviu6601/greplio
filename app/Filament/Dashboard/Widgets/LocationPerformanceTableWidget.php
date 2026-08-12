<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\LocationPerformanceTableService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class LocationPerformanceTableWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.location-performance-table-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array{status_line: string, cards: array<int, array<string, mixed>>}
     */
    public function tableData(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [
                'status_line' => __('No locations yet. Add a location to see performance data.'),
                'cards' => [],
            ];
        }

        $locationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return app(LocationPerformanceTableService::class)
            ->build($tenant->id, $locationIds);
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    public function periodColumns(): array
    {
        return [
            ['key' => '1d', 'label' => __('1 day')],
            ['key' => '7d', 'label' => __('7 days')],
            ['key' => '3m', 'label' => __('3 months')],
            ['key' => '6m', 'label' => __('6 months')],
            ['key' => '12m', 'label' => __('12 months')],
        ];
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    public function metricRows(): array
    {
        return [
            ['group' => __('Reputation')],
            ['key' => 'rating_change', 'label' => __('Rating change')],
            ['key' => 'rating_change_percent', 'label' => __('Rating change %')],
            ['group' => __('Review growth')],
            ['key' => 'reviews_gained', 'label' => __('Reviews gained')],
            ['key' => 'review_growth_percent', 'label' => __('Review growth %')],
            ['group' => __('Reviews by star')],
            ['key' => 'star_1', 'label' => __('1★ reviews')],
            ['key' => 'star_2', 'label' => __('2★ reviews')],
            ['key' => 'star_3', 'label' => __('3★ reviews')],
            ['key' => 'star_4', 'label' => __('4★ reviews')],
            ['key' => 'star_5', 'label' => __('5★ reviews')],
            ['group' => __('Growth engine')],
            ['key' => 'qr_scans', 'label' => __('QR scans')],
            ['key' => 'invitations_sent', 'label' => __('Review invitations sent')],
            ['key' => 'failed_invitations', 'label' => __('Failed invitations')],
            ['key' => 'posts_posted', 'label' => __('Posts posted')],
            ['group' => __('Actions')],
            ['key' => 'reported_1star', 'label' => __('Reported 1★ reviews')],
        ];
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    public function metricCell(array $metric, string $key): string
    {
        return match ($key) {
            'rating_change' => $this->signedDecimal($metric['rating_change'] ?? null, 2),
            'rating_change_percent' => $this->signedPercent($metric['rating_change_percent'] ?? null),
            'reviews_gained' => $this->reviewGrowth((int) ($metric['reviews_gained'] ?? 0)),
            'review_growth_percent' => $this->growthPercent($metric),
            'star_1' => $this->countCell($metric['star_counts'][1] ?? null),
            'star_2' => $this->countCell($metric['star_counts'][2] ?? null),
            'star_3' => $this->countCell($metric['star_counts'][3] ?? null),
            'star_4' => $this->countCell($metric['star_counts'][4] ?? null),
            'star_5' => $this->countCell($metric['star_counts'][5] ?? null),
            'qr_scans', 'invitations_sent', 'failed_invitations', 'posts_posted' => '—',
            'reported_1star' => $this->countCell($metric['reported_1star'] ?? null),
            default => '—',
        };
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    public function metricTone(array $metric, string $key): string
    {
        return match ($key) {
            'rating_change', 'rating_change_percent' => $this->signedTone($metric[$key] ?? null),
            'reviews_gained', 'review_growth_percent' => ($metric['reviews_gained'] ?? 0) > 0
                ? 'text-emerald-600 dark:text-emerald-400'
                : 'text-gray-600 dark:text-gray-400',
            'reported_1star' => ($metric['reported_1star'] ?? 0) > 0
                ? 'text-red-600 dark:text-red-400'
                : 'text-gray-600 dark:text-gray-400',
            default => 'text-gray-600 dark:text-gray-400',
        };
    }

    public function currentRating(?float $rating): string
    {
        return $rating === null ? '—' : number_format($rating, 2, '.', '');
    }

    private function signedDecimal(?float $value, int $decimals): string
    {
        if ($value === null) {
            return '—';
        }

        $rounded = round($value, $decimals);

        if ($rounded === 0.0) {
            return number_format(0.0, $decimals, '.', '');
        }

        return ($rounded > 0 ? '+' : '').number_format($rounded, $decimals, '.', '');
    }

    private function signedPercent(?float $value): string
    {
        if ($value === null) {
            return '—';
        }

        $rounded = round($value, 1);

        if ($rounded === 0.0) {
            return '0.0%';
        }

        return ($rounded > 0 ? '+' : '').number_format($rounded, 1, '.', '').'%';
    }

    private function reviewGrowth(int $count): string
    {
        return $count > 0 ? '+'.$count : '0';
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    private function growthPercent(array $metric): string
    {
        if (($metric['review_growth_is_new'] ?? false) === true) {
            return __('new');
        }

        return $this->signedPercent($metric['review_growth_percent'] ?? null);
    }

    private function countCell(mixed $value): string
    {
        return $value === null ? '—' : (string) $value;
    }

    private function signedTone(mixed $value): string
    {
        if (! is_numeric($value)) {
            return 'text-gray-500 dark:text-gray-400';
        }

        $value = (float) $value;

        if ($value > 0) {
            return 'text-emerald-600 dark:text-emerald-400';
        }

        if ($value < 0) {
            return 'text-red-600 dark:text-red-400';
        }

        return 'text-gray-600 dark:text-gray-400';
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
