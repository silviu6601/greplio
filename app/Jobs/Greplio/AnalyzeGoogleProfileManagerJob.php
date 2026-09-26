<?php

namespace App\Jobs\Greplio;

use App\Models\GoogleProfileHealthPreparation;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use App\Services\Greplio\ProfileManager\ProfileBusinessInformationPreparer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;

/**
 * Step 28A.1 — the production efficiency contract for Profile Manager analysis.
 *
 * Analysis is async only (never on a page render), reuses the existing Greplio
 * intelligence queue, and is fingerprint-stable: when the verified facts,
 * playbook and prompt version are unchanged, the stored plan answers the same
 * question and no paid call happens. A failed attempt is retryable and can
 * never overwrite a good previous plan (the engine keeps the last good row).
 */
class AnalyzeGoogleProfileManagerJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /*
     * Step 44 — an empty provider completion is transient, so the job keeps a
     * small bounded retry ladder with escalating backoff instead of burning
     * three quick attempts.
     */
    public int $tries = 4;

    public int $backoff = 120;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public int $timeout = 600;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $locationId,
    ) {
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-intelligence');
            $this->onQueue('profile-intelligence');
        }
    }

    public function uniqueId(): string
    {
        return 'greplio:google-profile-manager:'.$this->locationId;
    }

    public function handle(
        GoogleProfileManagerIntelligenceEngine $engine,
        GoogleProfileFactsBuilder $facts,
        GoogleProfilePlaybookService $playbook,
        ?GoogleProfileHealthIssueMaterializer $materializer = null,
        ?ProfileBusinessInformationPreparer $preparer = null,
    ): void {
        $materializer ??= app(GoogleProfileHealthIssueMaterializer::class);

        $location = Location::query()->find($this->locationId);

        if ($location === null) {
            return;
        }

        $playbookSummary = $playbook->summary();
        $context = $facts->build(
            $location,
            $playbookSummary['hash'],
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        $current = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->first();

        /*
         * Unchanged fingerprint + current prompt version = no paid call.
         */
        if ($current !== null
            && $current->contract_valid
            && $current->context_fingerprint === $context['fingerprint']) {
            /*
             * The plan is current, but the issue rows are the customer-facing
             * workflow: keep them in sync with the facts on every run.
             */
            $materializer->materializeLocation($location);
            $this->prepareBusinessInformation($location, $context, $preparer);

            return;
        }

        $result = $engine->analyze($location, true);

        $materializer->materializeLocation($location);
        $this->prepareBusinessInformation($location, $context, $preparer);

        if ($result->contractValid) {
            return;
        }

        /*
         * The retryable failure is already persisted (and a good previous plan
         * is preserved). A queued worker retries with backoff; an inline
         * execution must not break the dispatch that triggered it.
         */
        if ($this->job instanceof SyncJob) {
            return;
        }

        throw new RuntimeException('google_profile_manager_retryable: '.($result->failureReason ?? 'unknown'));
    }

    /**
     * Step 35B — prepare (never publish) grounded business-information wording
     * only when the profile facts changed. An unchanged fingerprint reuses the
     * stored preparation, so no extra paid call happens.
     *
     * @param  array<string, mixed>  $context
     */
    private function prepareBusinessInformation(
        Location $location,
        array $context,
        ?ProfileBusinessInformationPreparer $preparer,
    ): void {
        $preparer ??= app(ProfileBusinessInformationPreparer::class);

        $existing = GoogleProfileHealthPreparation::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('artifact_type', GoogleProfileHealthPreparation::TYPE_BUSINESS_INFORMATION)
            ->first();

        if ($existing !== null
            && (string) $existing->context_fingerprint === $preparer->groundingFingerprint((array) ($context['facts'] ?? []))
            && (string) $existing->prompt_version === ProfileBusinessInformationPreparer::PROMPT_VERSION) {
            return;
        }

        $preparer->prepare($location, $context);
    }
}
