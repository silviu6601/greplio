<?php

namespace App\Services\Prospects;

use App\Models\ProspectAdminAudit;
use App\Models\ProspectRightsReview;
use App\Models\User;
use App\Services\ConfigService;

class ProspectSettingsService
{
    private const PREFIX = 'services.prospect_intelligence.';

    public function __construct(private readonly ConfigService $config) {}

    public function publicEnabled(): bool
    {
        return $this->boolean('public_enabled');
    }

    public function rightsConfirmed(): bool
    {
        return $this->boolean('rights_confirmed');
    }

    public function aiEnabled(): bool
    {
        if (config('profile_audit.internal_benchmark.runtime_ai_enabled') !== null) {
            return (bool) config('profile_audit.internal_benchmark.runtime_ai_enabled');
        }

        return $this->boolean('ai_enabled');
    }

    public function paused(): bool
    {
        return $this->boolean('paused');
    }

    public function dailyLimit(): float
    {
        return $this->float('daily_cost_limit_usd');
    }

    public function totalLimit(): float
    {
        return $this->float('total_cost_limit_usd');
    }

    public function reportTtlDays(): int
    {
        return max(1, (int) $this->config->get(self::PREFIX.'report_ttl_days', '14'));
    }

    public function retentionDays(): int
    {
        return max(1, (int) $this->config->get(self::PREFIX.'provider_content_retention_days', '30'));
    }

    public function accessMode(): string
    {
        $mode = (string) $this->config->get(self::PREFIX.'access_mode', 'public');

        return in_array($mode, ['public', 'dev_code'], true) ? $mode : 'public';
    }

    public function accessCode(): string
    {
        return trim((string) $this->config->get(self::PREFIX.'access_code', ''));
    }

    public function canRun(): bool
    {
        return $this->publicEnabled()
            && $this->rightsConfirmed()
            && ! $this->paused()
            && $this->dailyLimit() > 0
            && $this->totalLimit() > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function effectiveConfiguration(): array
    {
        return [
            'public_enabled' => $this->publicEnabled(),
            'rights_confirmed' => $this->rightsConfirmed(),
            'ai_enabled' => $this->aiEnabled(),
            'paused' => $this->paused(),
            'daily_cost_limit_usd' => $this->dailyLimit(),
            'total_cost_limit_usd' => $this->totalLimit(),
            'report_ttl_days' => $this->reportTtlDays(),
            'provider_content_retention_days' => $this->retentionDays(),
            'access_mode' => $this->accessMode(),
            'access_code_configured' => $this->accessCode() !== '',
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values, User $actor, string $event = 'settings_updated'): void
    {
        $allowed = [
            'public_enabled',
            'rights_confirmed',
            'ai_enabled',
            'paused',
            'daily_cost_limit_usd',
            'total_cost_limit_usd',
            'report_ttl_days',
            'provider_content_retention_days',
            'access_mode',
            'access_code',
        ];
        $old = [];
        $new = [];

        foreach (array_intersect_key($values, array_flip($allowed)) as $key => $value) {
            if ($key === 'access_code' && trim((string) $value) === '') {
                continue;
            }

            $old[$key] = $this->config->get(self::PREFIX.$key);
            $stored = match ($key) {
                'public_enabled', 'rights_confirmed', 'ai_enabled', 'paused' => (bool) $value ? '1' : '0',
                'daily_cost_limit_usd', 'total_cost_limit_usd' => number_format(max(0, (float) $value), 2, '.', ''),
                'report_ttl_days', 'provider_content_retention_days' => (string) max(1, (int) $value),
                'access_mode' => in_array($value, ['public', 'dev_code'], true) ? (string) $value : 'dev_code',
                default => trim((string) $value),
            };
            $this->config->set(self::PREFIX.$key, $stored);
            $new[$key] = $key === 'access_code' && $stored !== '' ? '[configured]' : $stored;
        }

        ProspectAdminAudit::query()->create([
            'actor_id' => $actor->getKey(),
            'environment' => app()->environment(),
            'event' => $event,
            'old_values' => $this->maskSecrets($old),
            'new_values' => $new,
            'metadata' => ['scope' => 'dev_and_environment_specific'],
        ]);
    }

    /**
     * @param  array<int, string>  $sources
     * @param  array<int, string>  $coveredUses
     * @param  array<int, string>  $exclusions
     */
    public function recordRightsReview(
        User $actor,
        array $sources,
        array $coveredUses,
        array $exclusions,
        string $retentionNotes,
        ?string $unresolvedQuestions,
        bool $confirmed,
    ): ProspectRightsReview {
        $review = ProspectRightsReview::query()->create([
            'reviewed_by' => $actor->getKey(),
            'environment' => app()->environment(),
            'reviewed_at' => now(),
            'reviewed_sources' => array_values(array_filter(array_map('trim', $sources))),
            'covered_uses' => array_values(array_filter(array_map('trim', $coveredUses))),
            'exclusions' => array_values(array_filter(array_map('trim', $exclusions))),
            'retention_notes' => trim($retentionNotes),
            'unresolved_questions' => filled($unresolvedQuestions) ? trim($unresolvedQuestions) : null,
            'decision' => $confirmed ? 'permitted_with_scope' : 'not_confirmed',
        ]);

        ProspectAdminAudit::query()->create([
            'actor_id' => $actor->getKey(),
            'environment' => app()->environment(),
            'event' => 'rights_review_recorded',
            'old_values' => ['rights_confirmed' => $this->rightsConfirmed()],
            'new_values' => ['rights_confirmed' => $confirmed],
            'metadata' => ['rights_review_id' => $review->getKey(), 'scope' => 'dev_and_environment_specific'],
        ]);

        return $review;
    }

    private function boolean(string $key): bool
    {
        $value = $this->config->get(self::PREFIX.$key, '0');

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    private function float(string $key): float
    {
        return max(0, (float) $this->config->get(self::PREFIX.$key, '0'));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function maskSecrets(array $values): array
    {
        if (array_key_exists('access_code', $values)) {
            $values['access_code'] = filled($values['access_code']) ? '[configured]' : null;
        }

        return $values;
    }
}
