<?php

namespace App\Jobs;

use App\Models\ProspectReport;
use App\Services\GrowthReport\GrowthReportBuilder;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\LocationAnalysisService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;
use Throwable;

/** A failure leaves the previous report page in place. */
class GenerateGrowthReportJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Waiting for queued provider work uses attempts; real failures are limited separately.
    public int $tries = 15;

    public int $maxExceptions = 3;

    public int $uniqueFor = 10800;

    public int $timeout = 1500;

    public function __construct(public int $reportId) {}

    /** Gives a report its growth page: from the report it was copied from when possible, else by building it. */
    public static function ensure(ProspectReport $report, ?ProspectReport $source = null): void
    {
        $store = app(GrowthReportStore::class);
        if (! config('growth_report.enabled') || ! $report->isPubliclyAvailable() || $store->has($report)) {
            return;
        }
        if ($source !== null && $store->has($source)) {
            $store->adopt($source, $report);

            return;
        }
        $store->mark($report, 'preparing');
        // A source that is itself waiting points at the report whose job does the building.
        if ($source !== null) {
            $source = ProspectReport::query()->find($store->json($source, 'status.json')['waiting_for'] ?? null) ?? $source;
            if ($store->has($source)) {
                $store->adopt($source, $report);
                $store->mark($report, null);

                return;
            }
            // The same business is being built now: wait for it rather than buy everything twice.
            if ($store->state($source) === 'preparing') {
                $store->put($source, 'waiting.json', array_values(array_unique([...($store->json($source, 'waiting.json') ?? []), $report->getKey()])));
                $store->put($report, 'status.json', ['state' => 'preparing', 'at' => now()->toIso8601String(), 'waiting_for' => $source->getKey()]);

                return;
            }
            // A build that stopped part way keeps what it had already bought.
            $store->adopt($source, $report, ['evidence.json']);
        }
        self::dispatch($report->getKey())->onQueue('ai');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [120, 900];
    }

    public function uniqueId(): string
    {
        return 'growth-report:'.$this->reportId;
    }

    public function handle(GrowthReportBuilder $builder, GrowthReportStore $store): void
    {
        $report = ProspectReport::query()->find($this->reportId);

        if (! config('growth_report.enabled') || ! $report instanceof ProspectReport || ! $report->isPubliclyAvailable()) {
            return;
        }
        // A rebuild of an older report starts from what was already bought for it.
        $previous = ProspectReport::query()->where('uuid', (string) data_get($report->source_metadata, 'rebuild_of_report_uuid'))->first();
        if ($previous instanceof ProspectReport) {
            $store->adopt($previous, $report, ['evidence.json']);
        }
        try {
            $builder->build($report);
            $store->mark($report, null);
            foreach ($this->waiting($report) as $copy) {
                if ($store->has($report)) {
                    $store->adopt($report, $copy);
                    $store->mark($copy, null);
                    $this->tellWaitingLocations($copy);
                } else {
                    // Revoked while it was built: the waiting visitor gets a build of their own.
                    self::ensure($copy);
                }
            }
            $this->tellWaitingLocations($report);
        } catch (ProfileOptimizationException $exception) {
            if ($exception->category !== 'provider_pending') {
                throw $exception;
            }
            // Already paid for: come back and collect it.
            $this->release(300);
        } catch (InvalidArgumentException $exception) {
            // Trying again cannot change the answer.
            $this->fail($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $report = ProspectReport::query()->find($this->reportId);
        if ($report instanceof ProspectReport) {
            app(GrowthReportStore::class)->mark($report, 'failed');
            foreach ($this->waiting($report) as $copy) {
                app(GrowthReportStore::class)->mark($copy, 'failed');
            }
        }
    }

    /** A problem on one location never undoes a finished report. */
    private function tellWaitingLocations(ProspectReport $report): void
    {
        try {
            app(LocationAnalysisService::class)->reportReady($report);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return iterable<int, ProspectReport>  reports of the same business that wait for this build */
    private function waiting(ProspectReport $report): iterable
    {
        return ProspectReport::query()->whereNull('revoked_at')->findMany((array) app(GrowthReportStore::class)->json($report, 'waiting.json'));
    }
}
