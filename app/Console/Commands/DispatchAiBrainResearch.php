<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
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
                $service->request($feature, 'scheduled');
                $dispatched++;
            });

        $this->info("Dispatched {$dispatched} AI research module(s).");

        return self::SUCCESS;
    }
}
