<?php

namespace App\Services\Greplio\Manager;

/**
 * Step 42 — the component due contract. Expensive work is only ever allowed
 * when this decision says it is genuinely due.
 */
final readonly class ManagerDueDecision
{
    /**
     * @param  array<int, string>  $wouldPrepare
     */
    public function __construct(
        public bool $due,
        public string $reason,
        public ?string $skipReason = null,
        public bool $wouldUseAi = false,
        public bool $wouldUseProvider = false,
        public array $wouldPrepare = [],
    ) {}

    public static function skip(string $reason): self
    {
        return new self(due: false, reason: $reason, skipReason: $reason);
    }

    /**
     * @param  array<int, string>  $wouldPrepare
     */
    public static function due(
        string $reason,
        bool $wouldUseAi = false,
        bool $wouldUseProvider = false,
        array $wouldPrepare = [],
    ): self {
        return new self(
            due: true,
            reason: $reason,
            wouldUseAi: $wouldUseAi,
            wouldUseProvider: $wouldUseProvider,
            wouldPrepare: $wouldPrepare,
        );
    }
}
