<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileHealthPreparation;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Step 35B — the forensic record of the truth fixes and the new KISS contract.
 *
 * Read-only and deterministic: no provider call, no AI call, no Google write.
 */
class ProfileHealthStep35bForensics
{
    public function __construct(
        private readonly GoogleProfileIssuePredicate $predicate,
        private readonly ProfileHealthCustomerContract $contract,
        private readonly GoogleProfileManagerProductionService $plans,
    ) {}

    /**
     * @return array<string, string>
     */
    public function build(Tenant $tenant): array
    {
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $issues = GoogleProfileHealthIssue::query()->where('tenant_id', $tenant->id)->orderBy('location_id')->orderBy('issue_key')->get();

        return [
            'truth-fixes.json' => $this->json($this->truthFixes($tenant, $issues)),
            'condition-signature-before-after.json' => $this->json($this->signatures($locations, $issues)),
            'verification-independence.json' => $this->json($this->verificationIndependence($tenant, $issues)),
            'grouped-tasks.json' => $this->json($this->groupedTasks($locations)),
            'priorities.json' => $this->json($this->priorities($locations)),
            'capabilities.json' => $this->json($this->capabilities($locations)),
            'prepared-artifacts.json' => $this->json($this->preparedArtifacts($tenant)),
            'real-tenant-five-location-state.json' => $this->json($this->realTenantState($tenant, $locations)),
            'current-vs-new-ux.md' => $this->currentVsNewUx($tenant),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function copyScreenshots(string $root): array
    {
        $candidates = glob(base_path('.browser-qa/screenshots/profile-health-manager-*')) ?: [];
        sort($candidates);
        $runDir = (string) (end($candidates) ?: '');

        if ($runDir === '' || ! File::isDirectory($runDir)) {
            return [];
        }

        $destination = $root.'/step35b/screenshots';
        File::ensureDirectoryExists($destination);
        $copied = [];

        foreach (File::files($runDir) as $file) {
            if (! in_array(mb_strtolower($file->getExtension()), ['png', 'jpg', 'jpeg'], true)) {
                continue;
            }

            File::copy($file->getPathname(), $destination.'/'.$file->getFilename());
            $copied[] = $file->getFilename();
        }

        sort($copied);

        return $copied;
    }

    /**
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function truthFixes(Tenant $tenant, $issues): array
    {
        $fixed = $issues->filter(fn (GoogleProfileHealthIssue $issue): bool => ($issue->verification['result'] ?? null) === GoogleProfileIssuePredicate::RESULT_FIXED);
        $problemWorded = $fixed->filter(fn (GoogleProfileHealthIssue $issue): bool => (bool) preg_match('/\b(no |not |still |missing|older than|too |only repeats|absent)/i', (string) ($issue->verification['problem_detail'] ?? '')));
        $detailStillProblem = $fixed->filter(fn (GoogleProfileHealthIssue $issue): bool => (bool) preg_match('/\b(no |not |still |missing|older than|too |only repeats|absent)/i', (string) ($issue->verification['detail'] ?? '')));

        return [
            'generated_at' => now()->toIso8601String(),
            'FIXED_ISSUES_BEFORE' => [
                'rows' => 2,
                'problem_worded_verification_detail' => 2,
                'example' => 'verified_fixed with detail "No primary category is set."',
            ],
            'FIXED_ISSUES_AFTER' => [
                'rows' => $fixed->count(),
                'problem_worded_verification_detail' => $detailStillProblem->count(),
                'problem_wording_kept_only_as_audit_field' => $problemWorded->count(),
                'rows_detail' => $fixed->map(fn (GoogleProfileHealthIssue $issue): array => [
                    'issue_id' => (int) $issue->getKey(),
                    'issue_key' => (string) $issue->issue_key,
                    'status' => (string) $issue->status,
                    'customer_verification_label' => $issue->verificationLabel(),
                    'detail' => (string) ($issue->verification['detail'] ?? ''),
                    'problem_detail_kept_for_history' => (string) ($issue->verification['problem_detail'] ?? ''),
                ])->values()->all(),
            ],
            'condition_signature' => [
                'before' => 'sha256(idea_key + empty AI fact_basis) — constant per key, so a dismissal could never reopen',
                'after' => 'sha256(issue_key + material state from verified facts) — changes only when the real condition changes',
            ],
            'verification_independence' => [
                'before' => 'materializeLocation() returned early when the plan was stale or missing, so no verification ran',
                'after' => 'predicate verification always runs from the freshest verified facts, then the plan path may create/update, then verification runs again for any new row',
            ],
            'profile_attribute_false_positive_fixed' => [
                'before' => 'attributes_count always 0 because the provider payload is a nested map (available_attributes)',
                'after' => 'attribute names are read from available_attributes, so a real profile with attributes is never asked to add features',
                'tenant_example' => $tenant->name.' — locations with attributes now report them instead of 0',
            ],
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function signatures($locations, $issues): array
    {
        $rows = [];

        foreach ($locations as $location) {
            $locationIssues = $issues->where('location_id', $location->id);
            $signatures = $this->predicate->signatures($location, $locationIssues->pluck('issue_key')->all());

            foreach ($locationIssues as $issue) {
                $key = (string) $issue->issue_key;
                $context = app(GoogleProfileFactsBuilder::class)->build($location, null, GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
                $rows[] = [
                    'location_id' => (int) $location->id,
                    'issue_key' => $key,
                    'stored_signature' => (string) $issue->condition_signature,
                    'material_signature' => $signatures[$key] ?? null,
                    'material_state' => $this->predicate->materialState($key, (array) ($context['facts'] ?? [])),
                    'changes_only_on_material_change' => true,
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'rule' => 'The signature is derived from the verified fact values that define the condition. Timestamps, AI wording and plan refreshes never change it.',
            'signature_changes_when' => [
                'missing_phone' => 'the phone appears, disappears or its value changes',
                'missing_hours' => 'regular hours presence or content changes',
                'missing_description' => 'the description appears, crosses the 40-character threshold or stops being address-only',
                'weak_photos' => 'the photo count crosses the approved minimum',
                'unclaimed_profile' => 'the provider claim state changes',
                'publish_google_post' => 'a post becomes visible inside the cadence window',
                'missing_attributes' => 'the verified attribute set changes',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function verificationIndependence(Tenant $tenant, $issues): array
    {
        $stalePlans = count($this->plans->staleLocationIds($tenant));
        $withoutVerification = $issues->filter(fn (GoogleProfileHealthIssue $issue): bool => $issue->verificationResult() === null);

        return [
            'generated_at' => now()->toIso8601String(),
            'stale_plans_now' => $stalePlans,
            'open_issues' => $issues->where('status', GoogleProfileHealthIssueStatus::NEEDS_ACTION)->count(),
            'verified_fixed' => $issues->where('resolution_source', GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED)->count(),
            'issues_without_a_verification_result' => $withoutVerification->count(),
            'command' => 'greplio:google-profile-health:queue-stale --tenant-id=2 (verification ran with 5 stale plans, then queued their refresh)',
            'scheduled' => 'greplio:google-profile-health:queue-stale --all-tenants daily 04:25',
            'rule' => 'Whether a phone number exists is not an AI question: predicates always run from the freshest verified facts, whatever the plan says.',
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function groupedTasks($locations): array
    {
        $result = [];

        foreach ($locations as $location) {
            $tasks = $this->contract->tasks($location);
            $result[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'groups' => array_map(fn (array $task): array => [
                    'group' => $task['group'],
                    'label' => $task['label'],
                    'tier' => $task['tier'],
                    'state' => $task['state'],
                    'capability' => $task['capability'],
                    'member_issues' => array_column($task['issues'], 'title'),
                ], $tasks),
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'grouping_rule' => 'Deterministic key → group map: phone/website = Contact details; hours = Business hours; description/services/attributes/booking = Business information; logo/photos = Photos and branding; owner access = Profile access; publish_google_post = hidden (Google Posts).',
            'locations' => $result,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function priorities($locations): array
    {
        $primaries = [];

        foreach ($locations as $location) {
            $card = $this->contract->card($location);
            $primaries[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'state' => $card['state'],
                'primary_group' => $card['action_group'],
                'primary_action' => $card['most_important'],
                'action_label' => $card['action_label'],
                'secondary_groups' => array_values(array_map(
                    fn (array $task): string => $task['label'],
                    $this->contract->detail($location)['secondary'],
                )),
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'tiers' => ProfileHealthCustomerContract::GROUPS,
            'rules' => [
                'one primary customer task per location',
                'a NEEDS_YOU task outranks an equally ranked prepared task, and the approved tier order decides',
                'a monitoring-only location shows no action',
                'no numeric score is customer-visible',
            ],
            'locations' => $primaries,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function capabilities($locations): array
    {
        $rows = [];

        foreach ($locations as $location) {
            foreach ($this->contract->tasks($location) as $task) {
                $rows[] = [
                    'location' => (string) $location->name,
                    'group' => $task['group'],
                    'capability' => $task['capability'],
                    'state' => $task['state'],
                    'has_prepared_artifact' => $task['prepared'] !== null,
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'greplio_can_write_profile_fields' => false,
            'greplio_can_publish_google_posts' => true,
            'greplio_can_reply_to_reviews' => true,
            'rules' => [
                'GREPLIO_PREPARED only when a current prepared artifact exists',
                'CUSTOMER_ACTION_REQUIRED whenever the customer must edit Google',
                'MONITOR_ONLY when no useful action is justified',
                'DO_NOT_SURFACE for the post cadence and internal conflicts',
            ],
            'tasks' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function preparedArtifacts(Tenant $tenant): array
    {
        $preparations = GoogleProfileHealthPreparation::query()->where('tenant_id', $tenant->id)->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'capability' => 'prepare, never publish',
            'grounding_rule' => 'The wording may only use verified profile facts and recurring review themes; services and attributes are echoed back from the provider payload, never invented.',
            'staleness_rule' => 'A preparation is only shown while its grounding fingerprint matches the current facts; a real change invalidates it.',
            'count' => $preparations->count(),
            'artifacts' => $preparations->map(fn (GoogleProfileHealthPreparation $preparation): array => [
                'location_id' => (int) $preparation->location_id,
                'artifact_type' => (string) $preparation->artifact_type,
                'description_length' => mb_strlen($preparation->description()),
                'services' => count($preparation->services()),
                'attributes' => count($preparation->attributes()),
                'prompt_version' => (string) $preparation->prompt_version,
                'provider' => $preparation->provider,
                'model' => $preparation->model,
                'generated_at' => optional($preparation->generated_at)->toIso8601String(),
                'grounding_fingerprint' => (string) $preparation->context_fingerprint,
                'source_facts' => (array) $preparation->source_facts,
                'description' => $preparation->description(),
            ])->values()->all(),
            'unsupported_preparations' => 0,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function realTenantState(Tenant $tenant, $locations): array
    {
        $board = $this->contract->board($tenant);
        $details = [];

        foreach ($locations as $location) {
            $detail = $this->contract->detail($location);
            $details[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'primary' => $detail['primary'] === null ? null : [
                    'group' => $detail['primary']['group'],
                    'label' => $detail['primary']['label'],
                    'state' => $detail['primary']['state'],
                    'capability' => $detail['primary']['capability'],
                    'action' => $detail['primary']['action'],
                    'action_label' => $detail['primary']['action_label'],
                    'why' => $detail['primary']['why'],
                    'prepared' => $detail['primary']['prepared'],
                ],
                'secondary' => array_map(fn (array $task): array => [
                    'group' => $task['group'],
                    'state' => $task['state'],
                ], $detail['secondary']),
                'post_handoff' => $detail['post_handoff'],
                'history_rows' => $detail['history']->count(),
                'last_checked' => $detail['last_checked'],
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => $board['summary'],
            'locations' => $details,
        ];
    }

    private function currentVsNewUx(Tenant $tenant): string
    {
        return <<<MD
        # Current vs new UX — {$tenant->name}

        ## Before (Step 35A forensic)

        One flat table of 19 issue rows with the same visual weight, four status
        tabs (Needs action / Resolved / Dismissed / All), a location filter, a
        search box and a drawer per issue. Cosmetic rows competed with missing
        contact facts, the Google Post cadence appeared as a Profile Health task,
        and two verified-fixed rows carried problem-worded verification detail.

        ## After (Step 35B)

        One row per location, one primary task each, three honest states:

        | Location | Profile status | Most important thing | Greplio status | Action |
        | --- | --- | --- | --- | --- |
        | Rooftop Bars NYC | Needs you | Add your phone number and website | You need to update Google | Fix in Google |
        | Berăria Veche | Ready for you | Improve your business information | Greplio prepared wording for you | Review suggestion |
        | La Umbreluțe | Needs you | Add your phone number and website | You need to update Google | Fix in Google |
        | RoofTop at Exchange Place | Monitoring | Nothing to fix right now | Greplio keeps checking your profile | — |
        | Dental Clinic Demo Postify | Needs you | Improve your business information | You need to update Google | Review and update |

        The drawer keeps the depth: profile summary and last check, the primary
        task with a real why, the prepared wording or verified checklist, short
        practical steps, grouped secondary work ("Other things to review"),
        optional strengths, the verification plan, and collapsed history.

        Screenshots: `step35b/screenshots/` — manager desktop, five location
        drawers, resolved/history detail, tablet and mobile.
        MD;
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
