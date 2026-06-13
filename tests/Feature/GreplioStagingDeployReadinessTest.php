<?php

namespace Tests\Feature;

class GreplioStagingDeployReadinessTest extends FeatureTest
{
    public function test_staging_deploy_readiness_doc_exists_and_covers_required_checks(): void
    {
        $path = base_path('docs/greplio-staging-deploy-readiness.md');

        $this->assertFileExists($path);

        $doc = file_get_contents($path);

        foreach ([
            'php artisan migrate --force',
            'php artisan schedule:run',
            'php artisan queue:work',
            'php artisan horizon',
            'php artisan horizon:status',
            'docs/greplio-process-management.md',
            'systemd` or Supervisor',
            'sudo systemctl enable greplio-horizon',
            'sudo systemctl start greplio-horizon',
            'sudo systemctl status greplio-horizon --no-pager',
            'php artisan horizon:terminate',
            'Do not run both cron and a systemd scheduler timer',
            'Do not start Horizon from the Laravel scheduler',
            'greplio:failed-jobs-audit --include-seo-data',
            'greplio:location-monitoring-audit',
            'HORIZON_MEMORY_LIMIT=256',
            'greplio:staging-smoke-test',
            'greplio:mail-diagnostics',
            'SMTP provider logs',
            'SPF, DKIM, DMARC',
            'sender-domain alignment',
            'hello@example.com',
            'greplio:send-weekly-reports',
            'greplio:send-overdue-task-reminders',
            'greplio:send-scheduled-review-request-campaigns',
            'greplio:monitor-daily',
            'Mail',
            'Twilio',
            'Slack',
            'Teams',
            'DataForSEO',
            'storage:link',
            'Manual Staging Smoke Test',
            'create tenant',
            'add location',
            'external identity',
            'review sync',
            'review request campaign',
            'import leads',
            'QR asset',
            'restricted user scoping',
            'weekly report',
            'no secrets',
            'Advanced Monitoring Settings',
            'Google rating and Google total reviews come from the latest Business Profile snapshot',
            'synced reviews are used for recent reviews',
            'KPI cards for current values',
            'horizontal bar chart for location performance',
        ] as $requiredText) {
            $this->assertStringContainsString($requiredText, $doc);
        }
    }

    public function test_staging_deploy_readiness_docs_do_not_include_known_secret_values(): void
    {
        $docs = collect([
            base_path('docs/greplio-staging-deploy-readiness.md'),
            base_path('docs/greplio-operations-readiness.md'),
            base_path('docs/greplio-mvp-readiness.md'),
        ])->map(fn (string $path): string => file_get_contents($path))->implode("\n");

        foreach ([
            'smtp-secret-value',
            'twilio-secret-value',
            'secret-password',
            'secret-token',
            'https://hooks.slack.com/services/T000/B000/secret',
            'https://outlook.office.com/webhook/secret/path',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $docs);
        }
    }
}
