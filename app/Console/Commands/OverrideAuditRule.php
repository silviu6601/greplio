<?php

namespace App\Console\Commands;

use App\Services\ProfileAudit\DeterministicRuleOverrides;
use Illuminate\Console\Command;

class OverrideAuditRule extends Command
{
    protected $signature = 'greplio:audit-rule-override
        {rule : The stable rule identifier}
        {--threshold= : Numeric/boolean/string threshold override}
        {--severity= : Severity override (critical|high|medium|low)}
        {--classification= : Classification override}
        {--disable : Deactivate the rule}
        {--enable : Reactivate the rule}
        {--rollback : Remove the active override and restore the seed default}';

    protected $description = 'Apply or roll back an admin-approved deterministic audit rule override';

    public function handle(DeterministicRuleOverrides $overrides): int
    {
        $rule = (string) $this->argument('rule');

        if ($this->option('rollback')) {
            $this->line($overrides->rollback($rule)
                ? "Rolled back override for {$rule}."
                : "No active override found for {$rule}.");

            return self::SUCCESS;
        }

        $changes = [];

        if ($this->option('threshold') !== null) {
            $changes['threshold'] = $this->castThreshold((string) $this->option('threshold'));
        }

        if ($this->option('severity') !== null) {
            $changes['severity'] = (string) $this->option('severity');
        }

        if ($this->option('classification') !== null) {
            $changes['classification'] = (string) $this->option('classification');
        }

        if ($this->option('disable')) {
            $changes['active'] = false;
        }

        if ($this->option('enable')) {
            $changes['active'] = true;
        }

        if ($changes === []) {
            $this->error('Provide at least one override option.');

            return self::FAILURE;
        }

        $applied = $overrides->apply($rule, $changes);
        $this->info("Applied override for {$rule}: ".json_encode($applied['changes']));

        return self::SUCCESS;
    }

    private function castThreshold(string $value): int|float|string|bool
    {
        return match (true) {
            strtolower($value) === 'true' => true,
            strtolower($value) === 'false' => false,
            is_numeric($value) && str_contains($value, '.') => (float) $value,
            is_numeric($value) => (int) $value,
            default => $value,
        };
    }
}
