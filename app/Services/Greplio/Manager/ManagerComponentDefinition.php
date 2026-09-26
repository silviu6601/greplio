<?php

namespace App\Services\Greplio\Manager;

use Closure;

/**
 * Step 42 — one orchestrated specialist manager. The definition only carries
 * due/run callbacks that delegate to canonical paths; domain truth stays with
 * the specialist manager.
 */
final readonly class ManagerComponentDefinition
{
    /**
     * @param  Closure(ManagerRunContext): ManagerDueDecision  $due
     * @param  Closure(ManagerRunContext): ManagerComponentOutcome  $run
     */
    public function __construct(
        public string $key,
        public string $owner,
        public string $existingTrigger,
        public bool $existingScheduleOwns,
        public Closure $due,
        public Closure $run,
    ) {}
}
