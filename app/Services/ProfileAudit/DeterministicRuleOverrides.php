<?php

namespace App\Services\ProfileAudit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Admin-approved runtime overrides for deterministic audit rules.
 *
 * Overrides live in a JSON file outside PHP source so an approved threshold,
 * severity, classification, wording, evidence requirement or enabled state can
 * be activated and rolled back without editing code. The PHP catalogue remains
 * the safe seed default.
 */
class DeterministicRuleOverrides
{
    private const FILE = 'private/audit-rule-overrides.json';

    private const OVERRIDABLE = [
        'active', 'threshold', 'severity', 'classification', 'customer_message',
        'action_key', 'requires_owner_approval', 'applicable_conditions',
        'required_states', 'min_completeness',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function active(): array
    {
        return Cache::remember('deterministic-rule-overrides', 300, function (): array {
            return collect($this->all())
                ->filter(fn (array $override): bool => ($override['status'] ?? null) === 'active')
                ->map(fn (array $override): array => (array) ($override['changes'] ?? []))
                ->all();
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function apply(string $ruleId, array $changes): array
    {
        $changes = collect($changes)
            ->only(self::OVERRIDABLE)
            ->all();

        $all = $this->all();
        $all[$ruleId] = [
            'changes' => $changes,
            'status' => 'active',
            'applied_at' => now()->toIso8601String(),
            'previous' => $all[$ruleId]['changes'] ?? null,
        ];
        $this->write($all);
        Cache::forget('deterministic-rule-overrides');

        return $all[$ruleId];
    }

    public function rollback(string $ruleId): bool
    {
        $all = $this->all();

        if (! isset($all[$ruleId])) {
            return false;
        }

        unset($all[$ruleId]);
        $this->write($all);
        Cache::forget('deterministic-rule-overrides');

        return true;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        try {
            $content = Storage::disk('local')->get(self::FILE);
            $decoded = json_decode((string) $content, true);

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $overrides
     */
    private function write(array $overrides): void
    {
        Storage::disk('local')->put(
            self::FILE,
            json_encode($overrides, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}
