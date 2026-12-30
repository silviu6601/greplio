<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\ResearchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai-brain:dispatch-research')]
#[Description('Dispatch due Central AI Brain research jobs without running paid AI calls in the scheduler.')]
class DispatchAiBrainResearch extends Command
{
    public function handle(ResearchService $service): int
    {
        $dispatched = 0;

        AiBrainFeature::query()
            ->where('research_enabled', true)
            ->where('research_status', '!=', 'paused')
            ->where(fn ($query) => $query->whereNull('next_research_at')->orWhere('next_research_at', '<=', now()))
            ->orderBy('sort')
            ->each(function (AiBrainFeature $feature) use ($service, &$dispatched): void {
                // One blocked module (cost limit, missing prompt) must not stop the ones after it.
                try {
                    $service->request($feature, 'scheduled');
                    $dispatched++;
                } catch (AiBrainException $exception) {
                    $this->warn("Skipped {$feature->key}: {$exception->getMessage()}");
                }
            });

        $this->info("Dispatched {$dispatched} AI research module(s).");

        return self::SUCCESS;
    }
}
