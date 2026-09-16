<?php

namespace App\Services\Greplio\CustomerIssues\Research;

/**
 * Step 26A — one trusted source of customer-recovery / review-policy research.
 *
 * Providers run only during the periodic playbook refresh, never per review.
 * They return source metadata plus a bounded excerpt; raw content is digested,
 * extracted into structured guidance and then discarded.
 */
interface CustomerRecoveryResearchProvider
{
    public function name(): string;

    public function enabled(): bool;

    /**
     * @return array{sources: array<int, array<string, mixed>>, gaps: array<int, string>}
     */
    public function collect(): array;
}
