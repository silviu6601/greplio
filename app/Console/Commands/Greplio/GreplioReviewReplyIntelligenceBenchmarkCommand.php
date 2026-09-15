<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceBenchmarkSpec;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:review-reply-intelligence-benchmark {--json : Print the machine-readable benchmark contract as JSON (default)} {--markdown : Print the human-readable benchmark brief as Markdown}')]
#[Description('Print the Step 25A Review Reply Intelligence benchmark contract: structured generator output, relationship goals, CTA strategies and the quality director rubric. Read-only: makes no AI or provider calls.')]
class GreplioReviewReplyIntelligenceBenchmarkCommand extends Command
{
    public function handle(ReviewReplyIntelligenceBenchmarkSpec $spec): int
    {
        if ($this->option('json') && $this->option('markdown')) {
            $this->error('Use either --json or --markdown, not both.');

            return self::INVALID;
        }

        if ($this->option('markdown')) {
            $this->line($spec->toMarkdown());

            return self::SUCCESS;
        }

        $encoded = json_encode(
            $spec->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        if ($encoded === false) {
            $this->error('Unable to encode the benchmark contract.');

            return self::FAILURE;
        }

        $this->line($encoded);

        return self::SUCCESS;
    }
}
