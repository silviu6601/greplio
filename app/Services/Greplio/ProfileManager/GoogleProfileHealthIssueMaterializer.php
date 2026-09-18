<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\Tenant;
use App\Support\Greplio\ProfileManager\GoogleProfileFixPathCatalog;
use Illuminate\Support\Arr;

/**
 * Step 28B.1 — turn an approved Profile Manager plan into persistent issues.
 *
 * One issue per actionable improvement, keyed by tenant + location + semantic
 * key, so a refreshed plan updates the existing row instead of duplicating it.
 * Whether a problem is still present is decided by the verified facts (the
 * plan is built from them); the human lifecycle (resolved / dismissed) is never
 * overwritten by the AI.
 */
class GoogleProfileHealthIssueMaterializer
{
    /**
     * Actions that are internal data questions, never customer Google tasks.
     *
     * @var array<int, string>
     */
    private const NEVER_MATERIALIZED_KEYS = [
        'profile_data_conflict',
        'internal_data_conflict',
        'internal_data_conflict_review',
    ];

    public function __construct(
        private readonly GoogleProfileManagerProductionService $plans,
        private readonly GoogleProfilePlaybookService $playbook,
        private readonly GoogleProfileIssuePredicate $predicate,
    ) {}

    /**
     * @return array{locations: int, created: int, updated: int, reopened: int, verified: int, skipped_conflicts: int}
     */
    public function materializeTenant(int $tenantId, ?int $locationId = null): array
    {
        $totals = ['locations' => 0, 'created' => 0, 'updated' => 0, 'reopened' => 0, 'verified' => 0, 'skipped_conflicts' => 0];

        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->when($locationId !== null, fn ($query) => $query->whereKey($locationId))
            ->orderBy('id')
            ->get();

        foreach ($locations as $location) {
            $result = $this->materializeLocation($location);

            if (! ($result['materialized'] ?? false)) {
                continue;
            }

            $totals['locations']++;

            foreach (['created', 'updated', 'reopened', 'verified', 'skipped_conflicts'] as $key) {
                $totals[$key] += (int) $result[$key];
            }
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    public function materializeLocation(Location $location): array
    {
        $plan = $this->plans->planForLocation($location);

        /*
         * Without a stored plan Greplio knows nothing new about this profile:
         * never auto-resolve issues from a missing analysis.
         */
        if (! ($plan['has_plan'] ?? false)) {
            return ['materialized' => false, 'reason' => 'no_plan'];
        }

        /*
         * A plan that no longer matches the current verified facts must not
         * resolve or reopen anything: the refresh job will replace it first.
         */
        if (($plan['refresh_pending'] ?? false) === true) {
            return ['materialized' => false, 'reason' => 'stale_plan'];
        }

        $playbookVersion = $this->playbook->summary()['version'];
        $facts = (array) ($plan['plan_facts'] ?? []);
        $actions = [];

        if (is_array($plan['fix_first'])) {
            $actions[] = [$plan['fix_first'], GoogleProfileHealthIssue::ROLE_FIX_FIRST];
        }

        foreach ((array) $plan['next_actions'] as $action) {
            if (is_array($action)) {
                $actions[] = [$action, GoogleProfileHealthIssue::ROLE_NEXT];
            }
        }

        $now = now();
        $created = $updated = $reopened = $skippedConflicts = 0;

        foreach ($actions as [$action, $role]) {
            $canonicalKey = GoogleProfileFixPathCatalog::canonicalKey((string) ($action['issue_code'] ?? ''));

            if ($canonicalKey === '') {
                continue;
            }

            if (in_array($canonicalKey, self::NEVER_MATERIALIZED_KEYS, true)) {
                $skippedConflicts++;

                continue;
            }

            /*
             * The plan view model exposes the capability as `capability`; older
             * shapes used `action_capability`. Both must map to the same truth.
             */
            $capability = (string) ($action['action_capability']
                ?? $action['capability']
                ?? GoogleProfileManager::CAPABILITY_OPEN_GOOGLE);
            $signature = $this->conditionSignature($canonicalKey, (array) ($action['fact_basis'] ?? []), $facts);
            $attributes = [
                'issue_role' => $role,
                'priority' => (string) ($action['priority'] ?? GoogleProfileManager::PRIORITY_IMPROVE),
                'title' => (string) ($action['title'] ?? ''),
                'why_it_matters' => (string) ($action['why'] ?? ''),
                'how_to_fix_summary' => (string) ($action['action'] ?? ''),
                'how_to_fix_steps' => GoogleProfileFixPathCatalog::steps($canonicalKey, $capability),
                'how_to_fix_source' => GoogleProfileFixPathCatalog::source($playbookVersion),
                'action_capability' => $capability,
                'action_type' => (string) ($action['action_type'] ?? ''),
                'condition_signature' => $signature,
                'last_detected_at' => $now,
                'last_verified_at' => $now,
                'fact_basis' => (array) ($action['fact_basis'] ?? []),
                'plan_provenance' => [
                    'prompt_version' => GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
                    'playbook_version' => $playbookVersion,
                    'plan_fingerprint' => $plan['plan_fingerprint'] ?? null,
                    'plan_analyzed_at' => $plan['plan_analyzed_at'] ?? null,
                ],
            ];

            $issue = GoogleProfileHealthIssue::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('issue_key', $canonicalKey)
                ->first();

            if ($issue === null) {
                GoogleProfileHealthIssue::query()->create($attributes + [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'issue_key' => $canonicalKey,
                    'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
                    'first_detected_at' => $now,
                ]);
                $created++;

                continue;
            }

            $attributes = $this->applyLifecycle($issue, $attributes, $signature, $now, $reopened);
            $issue->update($attributes);
            $updated++;
        }

        /*
         * Verification is factual, never plan-based: every issue of this
         * location is checked against the deterministic condition, including
         * issues the AI plan no longer surfaces (they stay open).
         */
        $verification = $this->verifyAgainstFacts($location, $now);

        return [
            'materialized' => true,
            'created' => $created,
            'updated' => $updated,
            'reopened' => $reopened + $verification['reopened'],
            'verified' => $verification['verified'],
            'skipped_conflicts' => $skippedConflicts,
        ];
    }

    /**
     * A refreshed plan keeps the human lifecycle: a still-detected issue that a
     * human resolved is reopened with the reason recorded, a dismissed issue is
     * only reopened when the underlying condition materially changed.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applyLifecycle(
        GoogleProfileHealthIssue $issue,
        array $attributes,
        string $signature,
        mixed $now,
        int &$reopened,
    ): array {
        if ($issue->isResolved()) {
            $attributes['status'] = GoogleProfileHealthIssueStatus::NEEDS_ACTION;
            $attributes['resolution_source'] = null;
            $attributes['resolved_at'] = null;
            $attributes['resolved_by'] = null;
            $attributes['verified_fixed_at'] = null;
            $attributes['plan_provenance'] = array_merge((array) ($attributes['plan_provenance'] ?? []), [
                'reopened_at' => $now,
                'reopened_reason' => $issue->isVerifiedFixed()
                    ? 'still_detected_after_verified_fix'
                    : 'still_detected_in_latest_google_profile',
            ]);
            $reopened++;

            return $attributes;
        }

        if (! $issue->isDismissed()) {
            return $attributes;
        }

        $previous = (string) ($issue->condition_signature ?? '');

        if ($previous !== '' && $previous !== $signature) {
            $attributes['status'] = GoogleProfileHealthIssueStatus::NEEDS_ACTION;
            $attributes['dismissed_at'] = null;
            $attributes['dismissed_by'] = null;
            $attributes['dismissal_reason'] = null;
            $attributes['dismissal_note'] = null;
            $attributes['plan_provenance'] = array_merge((array) ($attributes['plan_provenance'] ?? []), [
                'reopened_at' => $now,
                'reopened_reason' => 'condition_changed_after_dismissal',
            ]);
            $reopened++;
        }

        return $attributes;
    }

    /**
     * The deterministic lifecycle: verified facts decide fixedness.
     *
     * - open + condition no longer true → verified fixed
     * - open + condition still true → stays open, even when the AI plan dropped it
     * - user resolved + still true → reopened as still detected
     * - user resolved + no longer true → upgraded to verified fixed
     * - dismissed → untouched here; the condition signature governs reopening
     * - unknown → never resolved, provenance records that Greplio could not check
     *
     * @return array{verified: int, reopened: int}
     */
    private function verifyAgainstFacts(Location $location, mixed $now): array
    {
        $issues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->get();

        if ($issues->isEmpty()) {
            return ['verified' => 0, 'reopened' => 0];
        }

        $evaluations = $this->predicate->evaluateMany($location, $issues->pluck('issue_key')->all());
        $verified = 0;
        $reopened = 0;

        foreach ($issues as $issue) {
            $evaluation = $evaluations[(string) $issue->issue_key] ?? null;

            if (! is_array($evaluation)) {
                continue;
            }

            $attributes = [
                'last_verified_at' => $now,
                'verification' => $evaluation + ['checked_at' => $now],
            ];

            if ($evaluation['result'] === GoogleProfileIssuePredicate::RESULT_UNKNOWN) {
                $issue->update($attributes);

                continue;
            }

            $stillPresent = $evaluation['result'] === GoogleProfileIssuePredicate::RESULT_PRESENT;

            if ($issue->isOpen()) {
                if (! $stillPresent) {
                    $attributes += [
                        'status' => GoogleProfileHealthIssueStatus::RESOLVED,
                        'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
                        'resolved_at' => $now,
                        'resolved_by' => null,
                        'verified_fixed_at' => $now,
                    ];
                    $verified++;
                }
            } elseif ($issue->isResolved() && $stillPresent) {
                $provenance = (array) ($issue->plan_provenance ?? []);
                $provenance['reopened_at'] = $now;
                $provenance['reopened_reason'] = 'still_detected_in_latest_google_profile';

                $attributes += [
                    'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
                    'resolution_source' => null,
                    'resolved_at' => null,
                    'resolved_by' => null,
                    'verified_fixed_at' => null,
                    'plan_provenance' => $provenance,
                ];
                $reopened++;
            } elseif ($issue->isResolved() && $issue->resolution_source !== GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED) {
                /*
                 * The human said it was done and the facts agree: promote the
                 * claim to verified instead of waiting forever.
                 */
                $attributes += [
                    'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
                    'verified_fixed_at' => $now,
                ];
            }

            $issue->update($attributes);
        }

        return ['verified' => $verified, 'reopened' => $reopened];
    }

    /**
     * A stable signature of the underlying condition, built only from the
     * verified fact values the action cited. AI wording changes never reopen a
     * dismissed issue on their own.
     *
     * @param  array<int, string>  $factBasis
     * @param  array<string, mixed>  $facts
     */
    private function conditionSignature(string $canonicalKey, array $factBasis, array $facts): string
    {
        $values = [];

        foreach ($factBasis as $path) {
            $value = data_get($facts, $path);

            if ($value !== null) {
                $values[$path] = is_scalar($value) ? $value : Arr::sortRecursive((array) $value);
            }
        }

        return hash('sha256', json_encode([$canonicalKey, $values], JSON_THROW_ON_ERROR));
    }
}
