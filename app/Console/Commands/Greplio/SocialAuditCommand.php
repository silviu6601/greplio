<?php

namespace App\Console\Commands\Greplio;

use App\Models\SocialAuditEvent;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:bundle-social:audit {--tenant= : Tenant UUID} {--limit=100}')]
#[Description('List recent social workspace audit events.')]
class SocialAuditCommand extends Command
{
    public function handle(): int
    {
        $events = SocialAuditEvent::query()
            ->with('tenant')
            ->when($this->option('tenant'), function ($query) {
                $tenantId = Tenant::query()->where('uuid', $this->option('tenant'))->value('id');

                $query->where('tenant_id', $tenantId);
            })
            ->latest()
            ->limit((int) $this->option('limit'))
            ->get()
            ->map(fn (SocialAuditEvent $event): array => [
                'id' => $event->id,
                'tenant' => Tenant::query()->whereKey($event->tenant_id)->value('uuid'),
                'event' => $event->event,
                'actor_type' => $event->actor_type,
                'actor_id' => $event->actor_id,
                'target_type' => $event->target_type,
                'target_id' => $event->target_id,
                'created_at' => $event->created_at?->toIso8601String(),
            ])
            ->all();

        $this->table(
            ['ID', 'Tenant', 'Event', 'Actor', 'Target', 'Created At'],
            $events,
        );

        return self::SUCCESS;
    }
}
