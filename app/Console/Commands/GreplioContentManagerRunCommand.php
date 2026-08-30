<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerOrchestrator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:content-manager:run {--tenant= : Tenant UUID to run} {--tenant-id= : Numeric tenant id alternative to --tenant} {--force : Run even when the automation gate is disabled} {--limit= : Override the per-run work budget}')]
#[Description('Run the Content Manager orchestrator once for one explicit tenant (Step 3D.1, no publish).')]
class GreplioContentManagerRunCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(GoogleContentManagerOrchestrator $orchestrator): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $options = [
            'force' => (bool) $this->option('force'),
        ];
        if ($this->option('limit') !== null) {
            $options['limit'] = max(1, (int) $this->option('limit'));
        }

        $result = $orchestrator->runForTenant($tenant, $options);

        $this->line(sprintf(
            'TENANT: %s (%s) · automation_enabled: %s · status: %s',
            $tenant->name,
            $tenant->uuid,
            $result['automation_enabled'] ? 'yes' : 'no',
            $result['status'],
        ));
        $this->line(sprintf(
            'LOCATIONS_CHECKED: %d · CONTENT_NEEDED: %d · ELIGIBLE: %d',
            $result['locations_checked'],
            $result['content_needed'],
            $result['eligible'],
        ));
        $this->line(sprintf(
            'POSTS_PREPARED: %d · IMAGES_PREPARED: %d · PARTIAL_SUCCESS: %d · BLOCKED: %d · FAILED: %d · SKIPPED: %d',
            $result['posts_prepared'],
            $result['images_prepared'],
            $result['partial_success'],
            $result['blocked'],
            $result['failed'],
            $result['skipped'],
        ));
        $this->line(sprintf(
            'TEXT_AI_CALLS: %d · IMAGE_AI_CALLS: %d · DURATION_MS: %d',
            $result['text_ai_calls'],
            $result['image_ai_calls'],
            $result['duration_ms'],
        ));

        return self::SUCCESS;
    }

    private function resolveTenant(): ?Tenant
    {
        if (filled($this->option('tenant-id'))) {
            return Tenant::query()->find((int) $this->option('tenant-id'));
        }

        if (filled($this->option('tenant'))) {
            return Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();
        }

        return null;
    }
}
