<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\GreplioWeeklyExecutiveReportBuilder;
use Illuminate\Console\Command;

/**
 * Step 7A — generate a real multi-location executive weekly report preview.
 *
 * Explicit tenant scope; persists the report row through the existing
 * WeeklyReport model and prints the safe preview URL. NEVER sends email.
 */
class GreplioHqGenerateWeeklyReportCommand extends Command
{
    protected $signature = 'greplio:hq:generate-weekly-report
        {--tenant= : Tenant UUID to scope to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}';

    protected $description = 'Generate the HQ executive weekly report preview (Step 7A, no email send)';

    public function handle(GreplioWeeklyExecutiveReportBuilder $builder): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>.');

            return self::FAILURE;
        }

        $user = $tenant->users()->first();
        if ($user === null) {
            $this->error('Tenant has no users.');

            return self::FAILURE;
        }

        $result = $builder->build($tenant, $user);

        $this->line('WEEKLY_REPORT #'.$result['report']->id.' generated (no email sent).');
        $this->line('PREVIEW_URL: '.$result['preview_url']);
        $this->line('SUMMARY: '.$result['report']->summary_text);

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
