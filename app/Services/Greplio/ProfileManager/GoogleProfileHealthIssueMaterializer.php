<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\Tenant;
use App\Support\Greplio\ProfileManager\GoogleProfileFixPathCatalog;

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

            if ($result['materialized'] ?? false) {
                $totals['locations']++;
            }

            /*
             * Step 35B — verification and reopen counts are always reported,
             * even when the plan itself was stale or missing.
             */
            foreach (['created', 'updated', 'reopened', 'verified', 'skipped_conflicts'] as $key) {
                $totals[$key] += (int) ($result[$key] ?? 0);
            }
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    public function materializeLocation(Location $location): array
    {
        /*
         * Step 35B — factual verification is independent of the AI plan.
         * Whether a phone number exists is not an AI question: the predicates
         * always run from the freshest verified profile facts, even when the
         * plan is stale, missing, or its refresh failed.
         */
        $verification = $this->verifyAgainstFacts($location, now());

        $plan = $this->plans->planForLocation($location);

        /*
         * Without a stored plan Greplio knows nothing new about this profile:
         * never auto-resolve issues from a missing analysis.
         */
        if (! ($plan['has_plan'] ?? false)) {
            return [
                'materialized' => false,
                'reason' => 'no_plan',
                'verified' => $verification['verified'],
                'reopened' => $verification['reopened'],
            ];
        }

        /*
         * A plan that no longer matches the current verified facts must not
         * resolve or reopen anything: the refresh job will replace it first.
         */
        if (($plan['refresh_pending'] ?? false) === true) {
            return [
                'materialized' => false,
                'reason' => 'stale_plan',
                'verified' => $verification['verified'],
                'reopened' => $verification['reopened'],
            ];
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
            /*
             * Step 35B — the signature describes the material underlying
             * condition from verified facts, never the AI's (often empty)
             * fact_basis list, so a dismissal only reopens when the real
             * condition changed.
             */
            $signature = $this->predicate->signature($canonicalKey, $facts);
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
            /*
             * Step 35B — verification now runs before the plan update, so a
             * reopened marker written by the predicate must survive the plan
             * refresh instead of being overwritten.
             */
            $attributes['plan_provenance'] = array_merge(
                (array) ($issue->plan_provenance ?? []),
                (array) ($attributes['plan_provenance'] ?? []),
            );
            $issue->update($attributes);
            $updated++;
        }

        /*
         * Step 35B — a freshly created or updated row must be verified in the
         * same run, so an issue is never left with an unverified state while the
         * predicate already knows the truth.
         */
        $after = $this->verifyAgainstFacts($location, $now);

        return [
            'materialized' => true,
            'created' => $created,
            'updated' => $updated,
            'reopened' => $reopened + $verification['reopened'] + $after['reopened'],
            'verified' => $verification['verified'] + $after['verified'],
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
}
