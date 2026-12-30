<?php

namespace App\Jobs;

use App\Models\GrowthOpportunityDecision;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\ServiceAliases;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExpandDeclinedService implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 120;

    public function __construct(public readonly int $decisionId) {}

    public function uniqueId(): string
    {
        return (string) $this->decisionId;
    }

    public function handle(ServiceAliases $aliases, BusinessIntelligenceContext $context): void
    {
        $decision = GrowthOpportunityDecision::query()->find($this->decisionId);

        if ($decision === null || $decision->superseded_at !== null || ! $decision->declinesService() || $decision->location === null) {
            return;
        }
        $category = (string) data_get($context->build($decision->location), 'categories.primary', '');
        $aliases->generate($decision->location, $decision->subject_key, $category);
    }
}
