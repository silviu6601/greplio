<?php

namespace App\Services\Greplio\Manager;

use App\Constants\ManagerComponentStatus;

/**
 * Step 42 — the result of executing one component in one manager run.
 */
final readonly class ManagerComponentOutcome
{
    /**
     * @param  array<int, string>  $prepared
     * @param  array<int, array<string, mixed>>  $workLog
     */
    public function __construct(
        public string $status,
        public ?string $skipReason = null,
        public ?string $errorCode = null,
        public int $aiCalls = 0,
        public int $providerCalls = 0,
        public int $workItemsCreated = 0,
        public ?string $humanAttentionState = null,
        public array $prepared = [],
        public array $workLog = [],
        public ?string $dueReason = null,
    ) {}

    public static function skipped(string $reason, ?string $humanAttentionState = null, array $workLog = []): self
    {
        return new self(
            status: ManagerComponentStatus::SKIPPED,
            skipReason: $reason,
            humanAttentionState: $humanAttentionState,
            workLog: $workLog,
        );
    }

    /**
     * @param  array<int, string>  $prepared
     * @param  array<int, array<string, mixed>>  $workLog
     */
    public static function completed(
        string $dueReason,
        int $workItemsCreated = 0,
        int $aiCalls = 0,
        int $providerCalls = 0,
        ?string $humanAttentionState = null,
        array $prepared = [],
        array $workLog = [],
    ): self {
        return new self(
            status: ManagerComponentStatus::COMPLETED,
            aiCalls: $aiCalls,
            providerCalls: $providerCalls,
            workItemsCreated: $workItemsCreated,
            humanAttentionState: $humanAttentionState,
            prepared: $prepared,
            workLog: $workLog,
            dueReason: $dueReason,
        );
    }

    public static function warning(string $errorCode, string $dueReason, ?string $humanAttentionState = null): self
    {
        return new self(
            status: ManagerComponentStatus::WARNING,
            errorCode: $errorCode,
            humanAttentionState: $humanAttentionState,
            dueReason: $dueReason,
        );
    }

    public static function failed(string $errorCode, string $dueReason): self
    {
        return new self(
            status: ManagerComponentStatus::FAILED,
            errorCode: $errorCode,
            dueReason: $dueReason,
        );
    }
}
