<?php

namespace Tests\Feature;

class GreplioProcessManagementDocsTest extends FeatureTest
{
    public function test_process_management_doc_exists_and_covers_horizon_and_scheduler_ownership(): void
    {
        $path = base_path('docs/greplio-process-management.md');

        $this->assertFileExists($path);

        $doc = file_get_contents($path);

        foreach ([
            'systemd` or Supervisor owns the long-running Horizon process',
            'cron or a `systemd` timer runs `php artisan schedule:run` every minute',
            'Horizon is not started by the Laravel scheduler',
            '`default`, `dataforseo`, and `seo`',
            'WorkingDirectory=/root/project/greplio',
            'ExecStart=/usr/bin/php artisan horizon',
            'Restart=always',
            'RestartSec=5',
            'TimeoutStopSec=3600',
            'storage/logs/horizon-systemd.log',
            'sudo systemctl enable greplio-horizon',
            'sudo systemctl start greplio-horizon',
            'sudo systemctl status greplio-horizon --no-pager',
            'journalctl -u greplio-horizon -f',
            'php artisan horizon:terminate',
            'composer install --no-dev --optimize-autoloader',
            'php artisan app:export-configs',
            '* * * * * cd /root/project/greplio && /usr/bin/php artisan schedule:run >> /dev/null 2>&1',
            'Use either cron or a timer, not both',
            'php artisan greplio:failed-jobs-audit --include-seo-data',
            'php artisan queue:failed',
            'php artisan greplio:staging-smoke-test --json',
            'Redis unavailable',
            'Stale code after deploy',
        ] as $requiredText) {
            $this->assertStringContainsString($requiredText, $doc);
        }
    }
}
