<?php

namespace Tests\Feature;

class GreplioMvpReleaseCandidateDocsTest extends FeatureTest
{
    public function test_release_candidate_doc_exists(): void
    {
        $this->assertFileExists(base_path('docs/greplio-mvp-release-candidate.md'));
    }

    public function test_doc_lists_staging_smoke_test_command(): void
    {
        $this->assertStringContainsString('greplio:staging-smoke-test', $this->doc());
    }

    public function test_doc_lists_demo_data_command_and_reset_dry_run_usage(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('greplio:seed-demo-data', $doc);
        $this->assertStringContainsString('--reset', $doc);
        $this->assertStringContainsString('--dry-run', $doc);
    }

    public function test_doc_lists_queue_and_scheduler_requirements(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Queue worker', $doc);
        $this->assertStringContainsString('Scheduler cron', $doc);
        $this->assertStringContainsString('php artisan schedule:list', $doc);
    }

    public function test_doc_includes_role_access_matrix(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Role And Access Matrix', $doc);
        $this->assertStringContainsString('HQ/admin', $doc);
        $this->assertStringContainsString('Regional/location manager', $doc);
        $this->assertStringContainsString('Read-only/compliance', $doc);
        $this->assertStringContainsString('Unassigned tenant user', $doc);
    }

    public function test_doc_includes_manual_qa_script(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Manual QA Script', $doc);
        $this->assertStringContainsString('Log in as HQ/admin', $doc);
        $this->assertStringContainsString('Confirm no secrets appear', $doc);
    }

    public function test_doc_includes_known_limitations(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Known Limitations', $doc);
        $this->assertStringContainsString('PDFs remain email-only', $doc);
        $this->assertStringContainsString('does not create billing or subscription records', $doc);
    }

    public function test_docs_do_not_contain_obvious_secret_values(): void
    {
        $docs = collect([
            base_path('docs/greplio-mvp-release-candidate.md'),
            base_path('docs/greplio-staging-deploy-readiness.md'),
            base_path('docs/greplio-operations-readiness.md'),
        ])->map(fn (string $path): string => file_get_contents($path))->implode("\n");

        foreach ([
            'smtp-secret-value',
            'twilio-secret-value',
            'secret-password',
            'secret-token',
            'xoxb-',
            'sk-live-',
            'sk_test_',
            'https://hooks.slack.com/services/T000/B000/secret',
            'https://outlook.office.com/webhook/secret/path',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $docs);
        }
    }

    private function doc(): string
    {
        return file_get_contents(base_path('docs/greplio-mvp-release-candidate.md'));
    }
}
