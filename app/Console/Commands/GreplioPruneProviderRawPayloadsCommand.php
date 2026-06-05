<?php

namespace App\Console\Commands;

use App\Models\ProviderRawPayload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('greplio:prune-provider-raw-payloads {--dry-run} {--tenant-id=} {--before=}')]
#[Description('Prune expired provider raw payloads without printing payload contents.')]
class GreplioPruneProviderRawPayloadsCommand extends Command
{
    public function handle(): int
    {
        $before = filled($this->option('before'))
            ? Carbon::parse((string) $this->option('before'))
            : now();

        $query = ProviderRawPayload::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $before);

        if (filled($this->option('tenant-id'))) {
            $query->where('tenant_id', (int) $this->option('tenant-id'));
        }

        $count = (clone $query)->count();

        if ($this->option('dry-run')) {
            $this->info("Provider raw payloads eligible for pruning: {$count}");

            return self::SUCCESS;
        }

        $deleted = 0;

        $query->orderBy('id')->chunkById(500, function ($payloads) use (&$deleted): void {
            foreach ($payloads as $payload) {
                $payload->delete();
                $deleted++;
            }
        });

        $this->info("Provider raw payloads pruned: {$deleted}");

        return self::SUCCESS;
    }
}
