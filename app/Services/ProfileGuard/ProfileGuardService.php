<?php

namespace App\Services\ProfileGuard;

use App\Jobs\RunProfileGuardJob;
use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\BusinessAiState;
use App\Models\BusinessManagerEvent;
use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Models\ProfileSnapshot;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\Prospects\PhoneNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProfileGuardService
{
    public function __construct(private readonly GoogleProfileReadService $profiles) {}

    public function request(Location $location, string $trigger = 'manual'): ProfileGuardScan
    {
        if (! config('services.profile_guard.enabled', true)) {
            throw new \LogicException('Profile Guard is disabled.');
        }

        return Cache::lock('profile-guard-request:'.$location->getKey(), 15)->block(5, function () use ($location, $trigger): ProfileGuardScan {
            $state = BusinessAiState::query()->where('location_id', $location->getKey())->firstOrFail();

            if (! $location->isGoogleConnected() || $state->isPaused()) {
                throw new \LogicException('Profile Guard requires a connected, active location.');
            }

            $existing = $location->profileGuardScans()->whereIn('status', ['queued', 'running'])->latest()->first();

            if ($existing instanceof ProfileGuardScan) {
                return $existing;
            }

            $scan = $location->profileGuardScans()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'status' => 'queued',
                'risk_level' => 'unknown',
            ]);
            $state->forceFill(['profile_guard_status' => 'queued'])->save();
            RunProfileGuardJob::dispatch($scan->getKey(), $trigger)->onQueue('ai');

            return $scan;
        });
    }

    public function run(ProfileGuardScan $scan): ProfileGuardScan
    {
        $lock = Cache::lock('profile-guard:'.$scan->location_id, 180);

        if (! $lock->get()) {
            throw new \LogicException('A Profile Guard scan is already running for this location.');
        }

        try {
            $scan->refresh();

            if (in_array($scan->status, ['completed', 'failed'], true)) {
                return $scan;
            }

            $scan->forceFill(['status' => 'running', 'started_at' => now()])->save();
            $location = $scan->location;
            $state = BusinessAiState::query()->where('location_id', $location->getKey())->firstOrFail();

            if (! $location->isGoogleConnected() || $state->isPaused()) {
                throw new \LogicException('The location was disconnected or paused before the guard scan.');
            }

            $current = $this->profiles->freshSnapshot($location);

            if ($current->status === 'failed') {
                throw new \RuntimeException('The authorized Google profile could not be read.');
            }

            $previous = $location->profileSnapshots()
                ->where('provider', 'bundle_social')
                ->where('status', 'completed')
                ->whereKeyNot($current->getKey())
                ->latest('captured_at')
                ->first();

            $features = AiBrainFeature::query()->where('key', 'policy_guard')->first();
            $knowledge = $features?->activeKnowledgeVersion();
            $findings = $this->findings($location, $current, $previous instanceof ProfileSnapshot ? $previous : null);
            $risk = $this->risk($findings);
            $summary = $this->summary($risk, $findings);
            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $features?->getKey(),
                'ai_knowledge_version_id' => $knowledge?->getKey(),
                'operation' => 'profile_guard_deterministic_scan',
                'provider' => 'deterministic',
                'model' => 'policy_rules',
                'status' => 'success',
                'input_summary' => ['location_id' => $location->getKey(), 'snapshot_uuid' => $current->uuid],
                'output_summary' => ['risk_level' => $risk, 'finding_count' => count($findings)],
                'estimated_cost' => 0,
                'cost_basis' => 'no_charge',
                'retention_expires_at' => now()->addDays(1),
            ]);

            DB::transaction(function () use ($scan, $state, $current, $previous, $findings, $risk, $summary, $knowledge, $execution): void {
                $scan->forceFill([
                    'snapshot_id' => $current->getKey(),
                    'previous_snapshot_id' => $previous?->getKey(),
                    'status' => 'completed',
                    'risk_level' => $risk,
                    'summary' => $summary,
                    'findings' => $findings,
                    'capability_matrix' => $current->capability_matrix,
                    'source_hash' => $current->content_hash,
                    'ai_knowledge_version_id' => $knowledge?->getKey(),
                    'knowledge_version' => $knowledge?->version,
                    'ai_execution_id' => $execution->getKey(),
                    'estimated_cost_usd' => 0,
                    'finished_at' => now(),
                    'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
                ])->save();
                $state->forceFill([
                    'profile_guard_status' => 'completed',
                    'profile_guard_risk_level' => $risk,
                    'last_profile_guard_at' => now(),
                    'next_profile_guard_at' => now()->addHours(max(1, (int) config('services.profile_guard.frequency_hours', 24))),
                ])->save();
                BusinessManagerEvent::query()->create([
                    'tenant_id' => $scan->tenant_id,
                    'location_id' => $scan->location_id,
                    'event' => 'profile_guard_completed',
                    'subject_type' => $scan->getMorphClass(),
                    'subject_id' => $scan->getKey(),
                    'data' => ['risk_level' => $risk, 'finding_count' => count($findings)],
                ]);
            });

            return $scan->refresh();
        } catch (Throwable $exception) {
            $scan->forceFill([
                'status' => 'failed',
                'risk_level' => 'unknown',
                'error_code' => 'profile_guard_failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(),
            ])->save();
            BusinessAiState::query()->where('location_id', $scan->location_id)->update([
                'profile_guard_status' => 'failed',
                'profile_guard_risk_level' => 'unknown',
                'last_error_category' => 'profile_guard_failed',
                'last_error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'next_profile_guard_at' => now()->addHours(6),
            ]);

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function resolutions(ProfileGuardScan $scan): array
    {
        return (array) $scan->resolutions;
    }

    public function resolve(ProfileGuardScan $scan, string $type): ProfileGuardScan
    {
        $this->assertFinding($scan, $type);
        $scan->forceFill([
            'resolutions' => [...$this->resolutions($scan), $type => ['status' => 'resolved', 'at' => now()->toIso8601String()]],
        ])->save();

        return $scan->refresh();
    }

    public function snooze(ProfileGuardScan $scan, string $type): ProfileGuardScan
    {
        $this->assertFinding($scan, $type);
        $scan->forceFill([
            'resolutions' => [...$this->resolutions($scan), $type => ['status' => 'snoozed', 'until' => now()->addHours(24)->toIso8601String()]],
        ])->save();

        return $scan->refresh();
    }

    public function dismiss(ProfileGuardScan $scan, string $type, string $reason): ProfileGuardScan
    {
        $this->assertFinding($scan, $type);
        $scan->forceFill([
            'resolutions' => [...$this->resolutions($scan), $type => ['status' => 'dismissed', 'reason' => mb_substr(trim($reason), 0, 500)]],
        ])->save();

        return $scan->refresh();
    }

    private function assertFinding(ProfileGuardScan $scan, string $type): void
    {
        $hasFinding = collect((array) $scan->findings)->contains(fn (array $finding): bool => ($finding['type'] ?? null) === $type);

        if (! $hasFinding) {
            throw new \InvalidArgumentException('Unknown profile guard finding.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findings(
        Location $location,
        ProfileSnapshot $current,
        ?ProfileSnapshot $previous,
    ): array {
        $profile = (array) $current->normalized;
        $findings = [];
        $description = trim((string) ($profile['description'] ?? ''));

        if (mb_strlen($description) > 750) {
            $findings[] = $this->finding(
                'description_limit',
                'high',
                'business_description',
                'Description exceeds Google’s documented limit',
                'The authorized description exceeds 750 characters.',
                'Shorten the description before requesting approval for any replacement.',
                false,
                ['authorized_profile.description.length'],
            );
        }

        if (preg_match('/https?:\/\/|www\./i', $description) === 1) {
            $findings[] = $this->finding(
                'description_link',
                'medium',
                'business_description',
                'Description may contain a link',
                'Link-like text was observed in the authorized description.',
                'Review the wording and prepare an approved correction if the link is not permitted.',
                true,
                ['authorized_profile.description'],
            );
        }

        $phone = (string) ($profile['primary_phone'] ?? '');
        $region = (string) ($profile['country_code'] ?? $profile['country'] ?? 'US');
        $normalizedPhone = app(PhoneNormalizer::class)->normalize($phone, $region);
        if ($phone !== '' && preg_match('/^\+[1-9]\d{7,14}$/', $normalizedPhone) !== 1) {
            $findings[] = $this->finding(
                'phone_format',
                'medium',
                'primary_phone',
                'Primary phone format needs review',
                'The authorized phone could not be normalized to a valid number for its market.',
                'Confirm the business phone before any change is proposed.',
                true,
                ['authorized_profile.primary_phone'],
            );
        }

        $website = (string) ($profile['website'] ?? '');
        if ($website !== '' && ! filter_var($website, FILTER_VALIDATE_URL)) {
            $findings[] = $this->finding(
                'website_invalid',
                'medium',
                'website',
                'Website URL needs review',
                'The authorized website is not an absolute valid URL.',
                'Confirm the official website before proposing a correction.',
                true,
                ['authorized_profile.website'],
            );
        }

        foreach ((array) $current->capability_matrix as $capability => $status) {
            if (in_array($status, ['failed', 'restricted'], true)) {
                $findings[] = $this->finding(
                    'capability_'.$capability,
                    'low',
                    (string) $capability,
                    'Provider capability could not be fully verified',
                    'Capability status: '.str_replace('_', ' ', (string) $status).'.',
                    'Do not treat the field as missing or safe to edit until the provider can be read.',
                    false,
                    ['capability_matrix.'.$capability],
                );
            }
        }

        if ($previous instanceof ProfileSnapshot) {
            foreach (['primary_category', 'primary_phone', 'website', 'regular_hours', 'description'] as $field) {
                $before = $this->canonical($this->profileValue($previous, $field));
                $after = $this->canonical($this->profileValue($current, $field));

                if ($before !== $after && ($before !== null || $after !== null)) {
                    $findings[] = $this->finding(
                        'changed_'.$field,
                        'low',
                        $field,
                        'Profile value changed since the previous scan',
                        'The authorized '.str_replace('_', ' ', $field).' changed between snapshots.',
                        'Review the change. Never revert a Google or customer change automatically.',
                        false,
                        ['snapshot_change.'.$field],
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * @param  array<int, string>  $evidence
     * @return array<string, mixed>
     */
    private function finding(
        string $type,
        string $severity,
        string $field,
        string $title,
        string $evidence,
        string $action,
        bool $customerInput,
        array $evidenceKeys,
    ): array {
        return [
            'type' => $type,
            'severity' => $severity,
            'field' => $field,
            'title' => $title,
            'evidence' => [$evidence],
            'recommended_action' => $action,
            'requires_customer_input' => $customerInput,
            'evidence_keys' => $evidenceKeys,
        ];
    }

    private function profileValue(ProfileSnapshot $snapshot, string $field): mixed
    {
        return match ($field) {
            'description' => data_get($snapshot->normalized, 'description'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            'website' => data_get($snapshot->normalized, 'website'),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours'),
            default => null,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function risk(array $findings): string
    {
        if (collect($findings)->contains(fn (array $finding): bool => $finding['severity'] === 'high')) {
            return 'high';
        }

        if (collect($findings)->contains(fn (array $finding): bool => $finding['severity'] === 'medium')) {
            return 'medium';
        }

        return $findings === [] ? 'low' : 'low';
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function summary(string $risk, array $findings): string
    {
        if ($findings === []) {
            return 'I found no current policy or profile-integrity issue requiring action.';
        }

        return 'I found '.count($findings).' profile guard item'.(count($findings) === 1 ? '' : 's')
            .' to review. The current risk level is '.$risk.'. No Google change was made.';
    }

    private function canonical(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }
}
