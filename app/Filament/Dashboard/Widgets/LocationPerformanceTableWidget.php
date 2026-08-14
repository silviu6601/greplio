<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\LocationPerformanceTableService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class LocationPerformanceTableWidget extends Widget
{
    public const UNAVAILABLE = '-';

    public const POSITIVE_TONE = 'text-emerald-600 dark:text-emerald-400 font-medium';

    public const RISK_TONE = 'text-red-600 dark:text-red-400 font-medium';

    public const WARNING_TONE = 'text-orange-600 dark:text-orange-400 font-medium';

    public const OPPORTUNITY_TONE = 'text-blue-600 dark:text-blue-400 font-medium';

    public const MUTED_TONE = 'text-gray-400 dark:text-gray-500';

    public const NEUTRAL_TONE = 'text-gray-700 dark:text-gray-300';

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
     * @return array<int, array{key: string, label: string, tooltip: string}>
     */
    public function periodColumns(): array
    {
        return [
            ['key' => '1d', 'label' => __('1 day'), 'tooltip' => __('Last rolling 24 hours through now.')],
            ['key' => '7d', 'label' => __('7 days'), 'tooltip' => __('Last rolling 7 days through now.')],
            ['key' => '3m', 'label' => __('3 months'), 'tooltip' => __('Last rolling 3 months through now.')],
            ['key' => '6m', 'label' => __('6 months'), 'tooltip' => __('Last rolling 6 months through now.')],
            ['key' => '12m', 'label' => __('12 months'), 'tooltip' => __('Last rolling 12 months through now.')],
        ];
    }

    /**
     * @return array<int, array{key: string, label: string, tooltip: string}>
     */
    public function metricRows(): array
    {
        return [
            ['group' => __('Reputation')],
            ['key' => 'rating', 'label' => __('Starting rating'), 'tooltip' => __('Google rating from the latest snapshot before this period started.')],
            ['key' => 'rating_change', 'label' => __('Rating change'), 'tooltip' => __('Current rating minus the rating at the start of this period.')],
            ['key' => 'rating_change_percent', 'label' => __('Rating change %'), 'tooltip' => __('Percentage change in Google rating relative to the rating at the start of this period.')],
            ['key' => 'reviews_gained', 'label' => __('New reviews'), 'tooltip' => __('New synced reviews created during this rolling period.')],
            ['key' => 'review_growth_percent', 'label' => __('Review growth %'), 'tooltip' => __('Percentage growth in total Google reviews relative to the review count at the start of this period.')],
            ['group' => __('Greplio activity')],
            ['key' => 'new_risk_alerts', 'label' => __('New risk alerts'), 'tooltip' => __('Risk alerts opened during this rolling period.')],
            ['key' => 'new_reply_drafts', 'label' => __('New reply drafts'), 'tooltip' => __('AI-assisted reply drafts created during this rolling period.')],
            ['key' => 'new_reportable_reviews', 'label' => __('New reportable reviews'), 'tooltip' => __('Reviews identified as potentially reportable during this rolling period.')],
            ['key' => 'new_staff_tasks', 'label' => __('New staff tasks'), 'tooltip' => __('Staff tasks created during this rolling period.')],
            ['key' => 'notifications_sent', 'label' => __('Notifications sent'), 'tooltip' => __('Greplio notifications delivered during this rolling period.')],
            ['key' => 'new_qr_assets', 'label' => __('New QR assets'), 'tooltip' => __('Review QR assets created during this rolling period.')],
            ['key' => 'invitations_sent', 'label' => __('Review invitations sent'), 'tooltip' => __('Review invitations sent during this rolling period.')],
            ['key' => 'new_seo_suggestions', 'label' => __('New SEO suggestions'), 'tooltip' => __('Local SEO suggestions created during this rolling period.')],
            ['key' => 'new_event_post_ideas', 'label' => __('New event post ideas'), 'tooltip' => __('Local event post ideas created during this rolling period.')],
            ['key' => 'posts_posted', 'label' => __('Posts posted'), 'tooltip' => __('Published Google posts during this rolling period.')],
            ['key' => 'qr_scans', 'label' => __('QR scans'), 'tooltip' => __('Known latest QR scan per review asset during this rolling period. Per-scan event history is not tracked yet.')],
            ['group' => __('Risk actions')],
            ['key' => 'reported_1star', 'label' => __('Reported 1★ reviews'), 'tooltip' => __('Manually reported one-star reviews during this rolling period.')],
            ['group' => __('Review breakdown'), 'tooltip' => __('New synced reviews by star rating during this rolling period.')],
            ['key' => 'star_1', 'label' => __('1★ reviews'), 'tooltip' => __('New one-star reviews during this rolling period.')],
            ['key' => 'star_2', 'label' => __('2★ reviews'), 'tooltip' => __('New two-star reviews during this rolling period.')],
            ['key' => 'star_3', 'label' => __('3★ reviews'), 'tooltip' => __('New three-star reviews during this rolling period.')],
            ['key' => 'star_4', 'label' => __('4★ reviews'), 'tooltip' => __('New four-star reviews during this rolling period.')],
            ['key' => 'star_5', 'label' => __('5★ reviews'), 'tooltip' => __('New five-star reviews during this rolling period.')],
        ];
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    public function metricCell(array $metric, string $key): string
    {
        return match ($key) {
            'rating' => $this->currentRating($metric['rating'] ?? null),
            'rating_change' => $this->signedDecimal($metric['rating_change'] ?? null, 2),
            'rating_change_percent' => $this->signedPercent($metric['rating_change_percent'] ?? null),
            'reviews_gained' => $this->signedCount((int) ($metric['reviews_gained'] ?? 0)),
            'review_growth_percent' => $this->signedPercent($metric['review_growth_percent'] ?? null),
            'star_1' => $this->countCell($metric['star_counts'][1] ?? null),
            'star_2' => $this->countCell($metric['star_counts'][2] ?? null),
            'star_3' => $this->countCell($metric['star_counts'][3] ?? null),
            'star_4' => $this->countCell($metric['star_counts'][4] ?? null),
            'star_5' => $this->countCell($metric['star_counts'][5] ?? null),
            'new_risk_alerts' => $this->countCell($metric['new_risk_alerts'] ?? null),
            'new_reply_drafts' => $this->countCell($metric['new_reply_drafts'] ?? null),
            'new_reportable_reviews' => $this->countCell($metric['new_reportable_reviews'] ?? null),
            'new_staff_tasks' => $this->countCell($metric['new_staff_tasks'] ?? null),
            'notifications_sent' => $this->countCell($metric['notifications_sent'] ?? null),
            'new_qr_assets' => $this->countCell($metric['new_qr_assets'] ?? null),
            'qr_scans' => $this->countCell($metric['qr_scans'] ?? null),
            'invitations_sent', 'posts_posted' => $this->countCell($metric[$key] ?? null),
            'new_seo_suggestions' => $this->countCell($metric['new_seo_suggestions'] ?? null),
            'new_event_post_ideas' => $this->countCell($metric['new_event_post_ideas'] ?? null),
            'reported_1star' => $this->countCell($metric['reported_1star'] ?? null),
            default => self::UNAVAILABLE,
        };
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    public function metricTone(array $metric, string $key): string
    {
        return match ($key) {
            'rating' => ($metric['rating'] ?? null) === null ? self::MUTED_TONE : self::NEUTRAL_TONE,
            'rating_change', 'rating_change_percent' => $this->signedTone($metric[$key] ?? null),
            'reviews_gained' => $this->signedTone($metric['reviews_gained'] ?? 0),
            'review_growth_percent' => $this->signedTone($metric['review_growth_percent'] ?? null),
            'star_1' => ($metric['star_counts'][1] ?? 0) > 0 ? self::RISK_TONE : self::NEUTRAL_TONE,
            'star_2' => ($metric['star_counts'][2] ?? 0) > 0 ? self::WARNING_TONE : self::NEUTRAL_TONE,
            'star_3' => self::NEUTRAL_TONE,
            'star_4', 'star_5' => ($metric['star_counts'][(int) substr($key, -1)] ?? 0) > 0 ? self::POSITIVE_TONE : self::NEUTRAL_TONE,
            'new_risk_alerts' => ($metric['new_risk_alerts'] ?? 0) > 0 ? self::RISK_TONE : self::NEUTRAL_TONE,
            'new_reply_drafts' => ($metric['new_reply_drafts'] ?? 0) > 0 ? self::WARNING_TONE : self::NEUTRAL_TONE,
            'new_reportable_reviews' => ($metric['new_reportable_reviews'] ?? 0) > 0 ? self::RISK_TONE : self::NEUTRAL_TONE,
            'new_staff_tasks' => ($metric['new_staff_tasks'] ?? 0) > 0 ? self::WARNING_TONE : self::NEUTRAL_TONE,
            'notifications_sent' => ($metric['notifications_sent'] ?? 0) > 0 ? self::OPPORTUNITY_TONE : self::NEUTRAL_TONE,
            'new_qr_assets' => ($metric['new_qr_assets'] ?? 0) > 0 ? self::POSITIVE_TONE : self::NEUTRAL_TONE,
            'qr_scans' => ($metric['qr_scans'] ?? 0) > 0 ? self::POSITIVE_TONE : self::NEUTRAL_TONE,
            'invitations_sent', 'posts_posted' => ($metric[$key] ?? 0) > 0 ? self::POSITIVE_TONE : self::NEUTRAL_TONE,
            'new_seo_suggestions', 'new_event_post_ideas' => ($metric[$key] ?? 0) > 0 ? self::OPPORTUNITY_TONE : self::NEUTRAL_TONE,
            'reported_1star' => ($metric['reported_1star'] ?? 0) > 0 ? self::RISK_TONE : self::NEUTRAL_TONE,
            default => self::NEUTRAL_TONE,
        };
    }

    public function currentRating(?float $rating): string
    {
        return $rating === null ? self::UNAVAILABLE : number_format($rating, 2, '.', '');
    }

    public function signedCount(int $count): string
    {
        return $count > 0 ? '+'.$count : (string) $count;
    }

    public function dashIfNull(mixed $value): string
    {
        return $value === null ? self::UNAVAILABLE : (string) $value;
    }

    private function signedDecimal(?float $value, int $decimals): string
    {
        if ($value === null) {
            return self::UNAVAILABLE;
        }

        $rounded = round($value, $decimals);

        if ($rounded === 0.0) {
            return number_format(0.0, $decimals, '.', '');
        }

        return ($rounded > 0 ? '+' : '').number_format($rounded, $decimals, '.', '');
    }

    private function signedPercent(?float $value, int $decimals = 1): string
    {
        if ($value === null) {
            return self::UNAVAILABLE;
        }

        $rounded = round($value, $decimals);

        if ($rounded === 0.0) {
            return number_format(0.0, $decimals, '.', '').'%';
        }

        return ($rounded > 0 ? '+' : '').number_format($rounded, $decimals, '.', '').'%';
    }

    private function countCell(mixed $value): string
    {
        return $value === null ? self::UNAVAILABLE : (string) $value;
    }

    private function signedTone(mixed $value): string
    {
        if (! is_numeric($value)) {
            return self::MUTED_TONE;
        }

        $value = (float) $value;

        if ($value > 0) {
            return self::POSITIVE_TONE;
        }

        if ($value < 0) {
            return self::RISK_TONE;
        }

        return self::NEUTRAL_TONE;
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
