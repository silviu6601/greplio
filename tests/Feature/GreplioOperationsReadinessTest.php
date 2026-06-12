<?php

namespace Tests\Feature;

class GreplioOperationsReadinessTest extends FeatureTest
{
    public function test_operations_readiness_docs_list_scheduler_queue_and_external_services(): void
    {
        $path = base_path('docs/greplio-operations-readiness.md');

        $this->assertFileExists($path);

        $docs = file_get_contents($path);

        $this->assertStringContainsString('php artisan schedule:run', $docs);
        $this->assertStringContainsString('queue:work', $docs);
        $this->assertStringContainsString('docs/greplio-process-management.md', $docs);
        $this->assertStringContainsString('systemd` or Supervisor', $docs);
        $this->assertStringContainsString('Horizon is not started by the Laravel scheduler', $docs);
        $this->assertStringContainsString('default`, `dataforseo`, and `seo` queues', $docs);
        $this->assertStringContainsString('long-running provider work runs in Horizon jobs', $docs);
        $this->assertStringContainsString('greplio:failed-jobs-audit --include-seo-data', $docs);
        $this->assertStringContainsString('greplio:location-monitoring-audit', $docs);
        $this->assertStringContainsString('/horizon is admin-only', $docs);
        $this->assertStringContainsString('check web middleware, session domain, APP_URL, secure cookies, browser cookies, and the runtime `horizon` middleware group', $docs);
        $this->assertStringContainsString('HORIZON_MEMORY_LIMIT=256', $docs);
        $this->assertStringContainsString('greplio:mail-diagnostics', $docs);
        $this->assertStringContainsString('SMTP provider logs', $docs);
        $this->assertStringContainsString('SPF, DKIM, DMARC', $docs);
        $this->assertStringContainsString('From address must not be `hello@example.com`', $docs);
        $this->assertStringContainsString('greplio:monitor-daily', $docs);
        $this->assertStringContainsString('greplio:send-scheduled-review-request-campaigns', $docs);
        $this->assertStringContainsString('greplio:send-overdue-task-reminders', $docs);
        $this->assertStringContainsString('greplio:send-weekly-reports', $docs);
        $this->assertStringContainsString('Mail', $docs);
        $this->assertStringContainsString('Twilio', $docs);
        $this->assertStringContainsString('Slack', $docs);
        $this->assertStringContainsString('Teams', $docs);
        $this->assertStringContainsString('DataForSEO', $docs);
    }
}
