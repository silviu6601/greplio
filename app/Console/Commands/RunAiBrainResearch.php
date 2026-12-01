<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
use App\Models\User;
use App\Services\AiBrain\ResearchService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai-brain:research {feature : Feature key} {--sync : Execute immediately instead of queueing} {--user= : Admin user ID for audit}')]
#[Description('Run one Central AI Brain research cycle.')]
class RunAiBrainResearch extends Command
{
    public function handle(ResearchService $service): int
    {
        $feature = AiBrainFeature::query()->where('key', $this->argument('feature'))->firstOrFail();
        $user = $this->option('user')
            ? User::query()->findOrFail($this->option('user'))
            : auth()->user();
        $run = $service->request($feature, 'manual', $user, ! (bool) $this->option('sync'));

        if ($this->option('sync')) {
            $run = $service->execute($run);
        }

        $this->info("Research run {$run->uuid}: {$run->status}");

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
