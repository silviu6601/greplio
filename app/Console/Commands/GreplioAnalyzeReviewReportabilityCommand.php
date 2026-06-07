<?php

namespace App\Console\Commands;

use App\Constants\ReviewReportabilityStatus;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:analyze-review-reportability {--tenant-id=} {--location-id=} {--review-id=} {--rating-max=3} {--force} {--dry-run} {--provider=} {--all-tenants}')]
#[Description('Analyze low-rating reviews for possible Google policy reportability without printing review text or raw payloads.')]
class GreplioAnalyzeReviewReportabilityCommand extends Command
{
    public function handle(ReviewReportabilityService $reviewReportabilityService): int
    {
        if (! $this->option('all-tenants') && blank($this->option('tenant-id'))) {
            $this->error('Provide --tenant-id or explicitly pass --all-tenants.');

            return self::FAILURE;
        }

        $ratingMax = max(1, min(5, (int) $this->option('rating-max')));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $provider = filled($this->option('provider')) ? (string) $this->option('provider') : null;
        $counts = $reviewReportabilityService->emptyCounts();
        $groupedCounts = [];

        $query = Review::query()
            ->with(['location', 'latestAnalysisResult'])
            ->where('rating', '<=', $ratingMax)
            ->orderBy('id');

        if (filled($this->option('tenant-id'))) {
            $query->where('tenant_id', (int) $this->option('tenant-id'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if (filled($this->option('review-id'))) {
            $query->whereKey((int) $this->option('review-id'));
        }

        $query->chunkById(250, function ($reviews) use (&$counts, &$groupedCounts, $force, $dryRun, $provider, $reviewReportabilityService): void {
            foreach ($reviews as $review) {
                $groupKey = $review->tenant_id.':'.$review->location_id;
                $groupedCounts[$groupKey] ??= array_merge($reviewReportabilityService->emptyCounts(), [
                    'tenant_id' => (int) $review->tenant_id,
                    'location_id' => (int) $review->location_id,
                    'location_name' => (string) ($review->location?->name ?? 'unknown'),
                ]);

                $counts['checked']++;
                $groupedCounts[$groupKey]['checked']++;

                if (! $force && ! $reviewReportabilityService->shouldAnalyzeByDefault($review)) {
                    $counts['skipped']++;
                    $groupedCounts[$groupKey]['skipped']++;

                    continue;
                }

                if ($dryRun) {
                    $counts['analyzed']++;
                    $groupedCounts[$groupKey]['analyzed']++;

                    continue;
                }

                $analysis = $reviewReportabilityService->analyzeReview($review, $force, $provider);
                $counts['analyzed']++;
                $groupedCounts[$groupKey]['analyzed']++;

                if (array_key_exists($analysis->status, $counts)) {
                    $counts[$analysis->status]++;
                    $groupedCounts[$groupKey][$analysis->status]++;
                }
            }
        });

        foreach ($this->locationRows($groupedCounts) as $row) {
            $this->line('tenant_id: '.$row['tenant_id'].' location_id: '.$row['location_id'].' checked: '.$row['checked'].' analyzed: '.$row['analyzed'].' skipped: '.$row['skipped'].' likely_reportable: '.$row[ReviewReportabilityStatus::LIKELY_REPORTABLE].' possibly_reportable: '.$row[ReviewReportabilityStatus::POSSIBLY_REPORTABLE].' not_reportable: '.$row[ReviewReportabilityStatus::NOT_REPORTABLE].' needs_human_review: '.$row[ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW]);
        }

        $this->line('total_checked: '.$counts['checked']);
        $this->line('total_analyzed: '.$counts['analyzed']);
        $this->line('total_skipped: '.$counts['skipped']);
        $this->line('total_likely_reportable: '.$counts[ReviewReportabilityStatus::LIKELY_REPORTABLE]);
        $this->line('total_possibly_reportable: '.$counts[ReviewReportabilityStatus::POSSIBLY_REPORTABLE]);
        $this->line('total_not_reportable: '.$counts[ReviewReportabilityStatus::NOT_REPORTABLE]);
        $this->line('total_needs_human_review: '.$counts[ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW]);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string, int|string>>  $groupedCounts
     * @return array<int, array<string, int|string>>
     */
    private function locationRows(array $groupedCounts): array
    {
        if ($groupedCounts !== []) {
            return array_values($groupedCounts);
        }

        $query = Location::query()->orderBy('tenant_id')->orderBy('id');

        if (filled($this->option('tenant-id'))) {
            $query->where('tenant_id', (int) $this->option('tenant-id'));
        }

        if (filled($this->option('location-id'))) {
            $query->whereKey((int) $this->option('location-id'));
        }

        return $query->get()
            ->map(fn (Location $location): array => [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'location_name' => $location->name,
                'checked' => 0,
                'analyzed' => 0,
                'skipped' => 0,
                ReviewReportabilityStatus::LIKELY_REPORTABLE => 0,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 0,
                ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 0,
                ReviewReportabilityStatus::NOT_REPORTABLE => 0,
                ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 0,
            ])
            ->all();
    }
}
