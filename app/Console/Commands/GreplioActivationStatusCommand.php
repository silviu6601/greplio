<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\GreplioActivationStateService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class GreplioActivationStatusCommand extends Command
{
    protected $signature = 'greplio:activation-status
        {--tenant= : Tenant id or uuid (defaults to every tenant)}
        {--observe : Persist the observable first-session activation events first}';

    protected $description = 'Report the deterministic activation state and controlled time-to-value timings.';

    public function handle(GreplioActivationStateService $activation): int
    {
        $tenants = $this->tenants();

        if ($tenants->isEmpty()) {
            $this->warn('No tenant matched.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            $owner = $tenant->users()
                ->get()
                ->first(fn (User $user): bool => $user->canAccessTenant($tenant));

            if ($owner === null) {
                $this->line($tenant->id.' '.$tenant->name.' — no accessible user');

                continue;
            }

            if ($this->option('observe')) {
                $activation->recordObservedMilestones($tenant);
            }

            $state = $activation->stateFor($tenant, $owner);

            $this->line($tenant->id.' · '.$tenant->name.' — '.$state['label'].' ('.$state['state'].')');
            $this->line('  progress '.$state['completed_steps'].'/'.$state['total_steps'].' · locations '.$state['locations_count'].' · monitored '.$state['monitored_count']);
            $this->line('  first value '.($state['first_value_ready'] ? 'ready' : 'not ready').' · responsible '.($state['responsible_person']['resolved'] ? 'set' : 'missing').' · notifications '.($state['notifications']['confirmed'] ? 'confirmed' : 'not confirmed'));

            $this->table(
                ['Metric', 'Seconds', 'Human'],
                collect($activation->timingsFor($tenant))
                    ->map(fn (?int $seconds, string $key): array => [
                        $key,
                        $seconds === null ? '—' : (string) $seconds,
                        $seconds === null ? 'not reached' : $this->human($seconds),
                    ])
                    ->values()
                    ->all(),
            );
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Tenant>
     */
    private function tenants(): Collection
    {
        $key = $this->option('tenant');

        return Tenant::query()
            ->when($key !== null, function ($query) use ($key): void {
                $query->where('id', (int) $key)->orWhere('uuid', (string) $key);
            })
            ->orderBy('id')
            ->get();
    }

    private function human(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.'s';
        }

        if ($seconds < 3600) {
            return round($seconds / 60, 1).'m';
        }

        return round($seconds / 3600, 1).'h';
    }
}
