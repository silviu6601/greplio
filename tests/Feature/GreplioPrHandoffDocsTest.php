<?php

namespace Tests\Feature;

class GreplioPrHandoffDocsTest extends FeatureTest
{
    public function test_pr_handoff_doc_exists(): void
    {
        $this->assertFileExists(base_path('docs/greplio-pr-handoff.md'));
    }

    public function test_doc_includes_branch_name(): void
    {
        $this->assertStringContainsString('greplio/fix-review-request-non-livewire-csv-upload', $this->doc());
    }

    public function test_doc_includes_latest_commit_hash_or_runtime_instruction(): void
    {
        $doc = $this->doc();

        $this->assertTrue(
            str_contains($doc, '95f0f84') || str_contains($doc, 'git rev-parse --short HEAD'),
        );
    }

    public function test_doc_lists_staging_smoke_test_command(): void
    {
        $this->assertStringContainsString('greplio:staging-smoke-test', $this->doc());
    }

    public function test_doc_lists_demo_data_command(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('greplio:seed-demo-data', $doc);
        $this->assertStringContainsString('--reset', $doc);
        $this->assertStringContainsString('--dry-run', $doc);
    }

    public function test_doc_lists_known_limitations(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Known Limitations', $doc);
        $this->assertStringContainsString('Weekly report PDFs are email-only', $doc);
        $this->assertStringContainsString('creates no billing or subscription records', $doc);
    }

    public function test_doc_includes_manual_qa_checklist(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Manual QA Checklist', $doc);
        $this->assertStringContainsString('Log in as HQ/admin', $doc);
        $this->assertStringContainsString('Google rating and total reviews use the latest Business Profile snapshot', $doc);
        $this->assertStringContainsString('trends use a line chart', $doc);
        $this->assertStringContainsString('Confirm no secrets appear', $doc);
    }

    public function test_doc_includes_recommended_pr_title_and_body(): void
    {
        $doc = $this->doc();

        $this->assertStringContainsString('Recommended PR Title', $doc);
        $this->assertStringContainsString('Recommended PR Body', $doc);
        $this->assertStringContainsString('Greplio MVP release candidate readiness', $doc);
    }

    public function test_docs_do_not_contain_obvious_secret_values(): void
    {
        $docs = collect([
            base_path('docs/greplio-pr-handoff.md'),
            base_path('docs/greplio-mvp-release-candidate.md'),
            base_path('docs/greplio-staging-deploy-readiness.md'),
            base_path('docs/greplio-operations-readiness.md'),
            base_path('docs/greplio-mvp-readiness.md'),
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
        return file_get_contents(base_path('docs/greplio-pr-handoff.md'));
    }
}
