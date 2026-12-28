<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use App\Services\TenantCreationService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * DEV demonstration only: one labeled workspace whose locations read retained report evidence.
 * No Google connection, no subscription and no purchase.
 */
class ProvisionIntelligenceQa extends Command
{
    protected $signature = 'intelligence:provision-qa {reports* : prospect report ids} {--email=greplio-intelligence-qa@example.com} {--password-file=} {--label= : appended to the name, to keep a test scenario apart from the real-evidence locations}';

    protected $description = 'Create or refresh the DEV QA workspace for recurring growth intelligence';

    public function handle(ContinuousIntelligenceService $intelligence, WeeklyManagerService $weekly, GrowthReportStore $store, SimulatedExecutionGuard $guard): int
    {
        // DEV runs with APP_ENV=production, so the trusted deployment tier decides.
        if (! $guard->isDevelopmentDeployment()) {
            $this->error('Refused outside a development deployment.');

            return self::FAILURE;
        }

        // Never buys: this command only reads what is already held.
        config(['services.dataforseo.spending_paused' => true]);
        app(AiBrainSeeder::class)->run(['category_intelligence', 'service_intelligence', 'product_intelligence', 'action_planning']);

        $user = User::query()->where('email', $this->option('email'))->first();
        if ($user === null) {
            $password = Str::password(24, symbols: false);
            $user = User::query()->forceCreate(['name' => 'QA intelligence owner', 'public_name' => 'QA owner', 'email' => $this->option('email'),
                'password' => Hash::make($password), 'email_verified_at' => now()]);
            if ($file = $this->option('password-file')) {
                file_put_contents($file, $this->option('email')."\n".$password."\n");
                chmod($file, 0600);
            }
        }
        $tenant = Tenant::query()->where('name', 'QA Continuous Intelligence')->first()
            ?? app(TenantCreationService::class)->createTenant($user);
        $tenant->update(['name' => 'QA Continuous Intelligence']);

        foreach (ProspectReport::query()->whereKey($this->argument('reports'))->get() as $report) {
            $snapshot = $store->json($report, 'snapshot.json');
            $name = (string) data_get($snapshot, 'report.name', app(WebsiteIdentity::class)->friendlyName((string) $report->business_name, []));
            $location = Location::query()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => Str::limit(trim($name.' '.$this->option('label')), 120, '')]);
            $intelligence->link($location, $report);
            $cycle = $weekly->run($location, 'manual');
            $this->line(sprintf('report %d -> location %d: %s, %d opportunities%s', $report->id, $location->id, $name,
                $intelligence->opportunities($location)->count(), isset($cycle->summary['intelligence_error']) ? ' (check failed)' : ''));
        }
        $this->line("tenant {$tenant->uuid}");

        return self::SUCCESS;
    }
}
