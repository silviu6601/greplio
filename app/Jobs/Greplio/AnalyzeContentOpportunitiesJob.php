<?php

namespace App\Jobs\Greplio;

use App\Models\ContentIdeaRefreshState;
use App\Models\Location;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;

/**
 * Step 29A — the production contract for Content Ideas.
 *
 * Content opportunity analysis is async only (never on a page render) and
 * fingerprint-stable: when the grounded inputs, prompt version and the active
 * idea set are unchanged, the stored ideas answer the same question and no paid
 * call happens. A failed provider run never replaces the last good ideas.
 */
class AnalyzeContentOpportunitiesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /*
     * Step 44 — see AnalyzeGoogleProfileManagerJob: empty provider completions
     * are transient and get a small bounded retry ladder.
     */
    public int $tries = 4;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public int $backoff = 120;

    public int $timeout = 600;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $locationId,
    ) {
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-intelligence');
            $this->onQueue('content-intelligence');
        }
    }

    public function uniqueId(): string
    {
        return 'greplio:content-ideas:'.$this->locationId;
    }

    public function handle(
        ContentOpportunityIntelligenceEngine $engine,
        ContentOpportunityFactsBuilder $facts,
    ): void {
        $location = Location::query()->find($this->locationId);

        if ($location === null) {
            return;
        }

        $context = $facts->build($location);

        /*
         * Unchanged inputs + current prompt version + a live active set = no
         * paid call. An empty active set is itself a reason to refresh: the
         * customer needs something to post next.
         */
        if ($this->poolIsCurrent($location, $context['fingerprint'])) {
            return;
        }

        $result = $engine->analyze($location, true);

        if (! $result->hasFailed()) {
            return;
        }

        /* Step 34B — the failure stays visible in the internal refresh record. */
        ContentIdeaRefreshState::record(
            $location,
            ContentIdeaRefreshState::STATUS_FAILED,
            ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            $context['fingerprint'],
        );

        /*
         * The failure preserved the previous ideas. A queued worker retries
         * with backoff; an inline execution must not break the dispatch that
         * triggered it.
         */
        if ($this->job instanceof SyncJob) {
            return;
        }

        throw new RuntimeException('content_opportunity_retryable: '.($result->failureReason ?? 'unknown'));
    }

    private function poolIsCurrent(Location $location, string $fingerprint): bool
    {
        return app(ContentOpportunityPoolService::class)->poolIsCurrent($location, $fingerprint);
    }
}
