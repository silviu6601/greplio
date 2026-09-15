<?php

namespace Tests\Feature;

use App\Console\Commands\Greplio\GreplioReviewReplyIntelligenceBenchmarkCommand;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceBenchmarkSpec;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Step 25A — the read-only benchmark contract command. It must print the
 * contract without touching the database or any AI/provider endpoint.
 */
class ReviewReplyIntelligenceBenchmarkCommandTest extends TestCase
{
    public function test_json_output_is_valid_and_carries_the_step25a_contract(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $this->artisan('greplio:review-reply-intelligence-benchmark', ['--json' => true])
            ->assertSuccessful();

        $payload = json_decode(
            $this->artisanOutput('greplio:review-reply-intelligence-benchmark', ['--json' => true]),
            true,
        );

        $this->assertIsArray($payload);
        $this->assertSame(ReviewReplyIntelligenceBenchmarkSpec::VERSION, $payload['version']);
        $this->assertContains('WIN_BACK', $payload['relationship_goals']);
        $this->assertContains('DIRECT_CONTACT', $payload['cta_strategies']);
        $this->assertSame(100, $payload['judge_contract']['rubric']['total_weight']);
        $this->assertArrayHasKey('relationship_policy_examples', $payload);
        $this->assertNotEmpty($payload['relationship_policy_examples']);
    }

    public function test_markdown_output_documents_the_rubric_and_the_judge_questions(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $markdown = $this->artisanOutput('greplio:review-reply-intelligence-benchmark', ['--markdown' => true]);

        $this->assertStringContainsString('Quality director rubric', $markdown);
        $this->assertStringContainsString('| Human / natural / believable | 20 |', $markdown);
        $this->assertStringContainsString('| CTA / retention / recovery quality | 15 |', $markdown);
        $this->assertStringContainsString('**100**', $markdown);
        $this->assertStringContainsString('RELATIONSHIP_GOAL', $markdown);
        $this->assertStringContainsString('CTA_STRATEGY', $markdown);
        $this->assertStringContainsString('CTA_NATURAL', $markdown);
        $this->assertStringContainsString('MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY', $markdown);
        $this->assertStringContainsString('Expected relationship policy', $markdown);
    }

    public function test_command_rejects_conflicting_output_flags(): void
    {
        $this->artisan('greplio:review-reply-intelligence-benchmark', [
            '--json' => true,
            '--markdown' => true,
        ])->assertExitCode(GreplioReviewReplyIntelligenceBenchmarkCommand::INVALID);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function artisanOutput(string $command, array $options): string
    {
        Artisan::call($command, $options);

        return Artisan::output();
    }
}
