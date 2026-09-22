<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Models\ContentIdea;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedStateResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Step 35A — the Profile Health product-value forensic.
 *
 * Read-only and deterministic: it classifies every stored issue into the
 * proposed future customer state, exposes what Greplio can actually do, finds
 * repeated or misleading wording, checks the stored verification against the
 * live predicate, and simulates the proposed customer state per location.
 * No provider call, no AI call, no Google write.
 */
class ProfileHealthStep35aForensics
{
    public const STATE_GREPLIO_CAN_HANDLE = 'GREPLIO_CAN_HANDLE';

    public const STATE_NEEDS_YOU = 'NEEDS_YOU';

    public const STATE_MONITORING = 'MONITORING';

    public const STATE_DO_NOT_SURFACE = 'DO_NOT_SURFACE';

    public const TIER_FACT_CONTACT = 1;

    public const TIER_FACT_STRUCTURE = 2;

    public const TIER_COMPLETENESS = 3;

    public const TIER_CONTENT = 4;

    /**
     * Owner access is real but its current evidence is medium trust, so it never
     * outranks a factual or completeness gap.
     */
    public const TIER_ACCESS = 5;

    public const TIER_COSMETIC = 6;

    /** Canonical customer action label per one-action group. */
    public const GROUP_LABELS = [
        'contact_details' => 'Contact details (phone and website)',
        'hours' => 'Opening hours',
        'category' => 'Business category',
        'profile_story' => 'Description, services and features',
        'photos_branding' => 'Photos and branding',
        'owner_access' => 'Owner access to the profile',
        'posting' => 'Google Post activity',
        'internal' => 'Internal data review',
    ];

    /** Stable order inside a tier, so the primary action never flickers. */
    private const KEY_WEIGHT = [
        'missing_phone' => 1,
        'missing_website' => 2,
        'missing_hours' => 3,
        'missing_primary_category' => 4,
    ];

    /**
     * The proposed future state, tier and one-customer-action group per
     * canonical issue key. Deterministic: no AI decides this table.
     *
     * @var array<string, array{state: string, tier: int, group: string, reason: string}>
     */
    private const CLASSIFICATION = [
        'missing_phone' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_FACT_CONTACT, 'group' => 'contact_details', 'reason' => 'A customer cannot call the business; the owner must supply the correct number.'],
        'missing_website' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_FACT_CONTACT, 'group' => 'contact_details', 'reason' => 'A customer cannot reach the website; the owner must supply the correct link.'],
        'missing_hours' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_FACT_CONTACT, 'group' => 'hours', 'reason' => 'Customers cannot tell when the business is open.'],
        'missing_primary_category' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_FACT_STRUCTURE, 'group' => 'category', 'reason' => 'The category tells Google what the business is.'],
        'missing_services' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_COMPLETENESS, 'group' => 'profile_story', 'reason' => 'Customers cannot see what the business offers; only the owner knows the real list.'],
        'missing_attributes' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_COMPLETENESS, 'group' => 'profile_story', 'reason' => 'Only the owner can confirm which features genuinely apply.'],
        'missing_description' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_COMPLETENESS, 'group' => 'profile_story', 'reason' => 'The description does not tell customers what this place is.'],
        'weak_photos' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_CONTENT, 'group' => 'photos_branding', 'reason' => 'Photos help customers decide; only the owner can supply real ones.'],
        'missing_cover_photo' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_COSMETIC, 'group' => 'photos_branding', 'reason' => 'A cover photo is useful but cosmetic compared with contact facts.'],
        'missing_logo' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_COSMETIC, 'group' => 'photos_branding', 'reason' => 'A logo is a nice-to-have, never the most important thing to fix.'],
        'missing_special_hours' => ['state' => self::STATE_MONITORING, 'tier' => self::TIER_FACT_CONTACT, 'group' => 'hours', 'reason' => 'Greplio has no verified upcoming closure or holiday, so there is nothing useful to change today.'],
        'publish_google_post' => ['state' => self::STATE_DO_NOT_SURFACE, 'tier' => self::TIER_CONTENT, 'group' => 'posting', 'reason' => 'Google Posts already owns publishing; Profile Health must not create a second posting task.'],
        'unclaimed_profile' => ['state' => self::STATE_NEEDS_YOU, 'tier' => self::TIER_ACCESS, 'group' => 'owner_access', 'reason' => 'Owner access gates every other change, but the evidence is medium trust and needs confirmation.'],
        'profile_data_conflict' => ['state' => self::STATE_DO_NOT_SURFACE, 'tier' => self::TIER_ACCESS, 'group' => 'internal', 'reason' => 'An internal data question is never a customer Google task.'],
    ];

    /** @var array<string, array{proposed: string, today: string, note: string}> */
    private const CAPABILITY_MATRIX = [
        'missing_phone' => ['today' => 'OPEN_GOOGLE deep link + guidance', 'proposed' => 'NEEDS_YOU (confirm number) then deep link', 'note' => 'Greplio cannot write profile fields; owner supplies the number.'],
        'missing_website' => ['today' => 'OPEN_GOOGLE deep link + guidance', 'proposed' => 'NEEDS_YOU (confirm URL) then deep link', 'note' => 'Greplio cannot write profile fields.'],
        'missing_hours' => ['today' => 'OPEN_GOOGLE deep link + guidance', 'proposed' => 'NEEDS_YOU (confirm hours) then deep link', 'note' => 'Greplio cannot write profile fields.'],
        'missing_primary_category' => ['today' => 'OPEN_GOOGLE deep link + guidance', 'proposed' => 'NEEDS_YOU only when the category is genuinely wrong', 'note' => 'Predicate-verified; never a style preference.'],
        'missing_description' => ['today' => 'OPEN_GOOGLE deep link + guidance', 'proposed' => 'GREPLIO_CAN_PREPARE wording, customer pastes and confirms', 'note' => 'Proposed only: today the fix text is guidance, not a ready paragraph.'],
        'missing_services' => ['today' => 'NEEDS_CUSTOMER_INFO checklist prompt', 'proposed' => 'NEEDS_YOU confirm list, Greplio prepares the wording', 'note' => 'Only the owner knows the real services.'],
        'missing_attributes' => ['today' => 'NEEDS_CUSTOMER_INFO checklist prompt', 'proposed' => 'NEEDS_YOU confirm checklist, Greplio prepares the update', 'note' => 'Only the owner knows which features apply.'],
        'weak_photos' => ['today' => 'OPEN_GOOGLE guidance', 'proposed' => 'NEEDS_YOU (owner supplies photos) + MONITORING otherwise', 'note' => 'Greplio cannot upload to Google Business Profile.'],
        'missing_logo' => ['today' => 'OPEN_GOOGLE guidance', 'proposed' => 'secondary NEEDS_YOU, tier cosmetic', 'note' => 'Never a primary action.'],
        'missing_cover_photo' => ['today' => 'OPEN_GOOGLE guidance', 'proposed' => 'secondary NEEDS_YOU, tier cosmetic', 'note' => 'Never a primary action.'],
        'missing_special_hours' => ['today' => 'OPEN_GOOGLE guidance', 'proposed' => 'MONITORING until a real closure window exists', 'note' => 'No verified upcoming closure in Greplio today.'],
        'publish_google_post' => ['today' => 'GREPLIO_CAN_DO when a destination is verified, else OPEN_GOOGLE', 'proposed' => 'hand off to Google Posts; never a Profile Health task', 'note' => 'Google Posts is the mature publishing workflow.'],
        'unclaimed_profile' => ['today' => 'OPEN_GOOGLE guidance', 'proposed' => 'NEEDS_YOU, conditional wording, low tier', 'note' => 'Medium-trust evidence; a verified Bundle destination suppresses it.'],
        'profile_data_conflict' => ['today' => 'never materialized', 'proposed' => 'DO_NOT_SURFACE', 'note' => 'Internal reconciliation, not a customer task.'],
    ];

    public function __construct(
        private readonly GoogleProfileManagerProductionService $plans,
        private readonly GoogleProfileIssuePredicate $predicate,
        private readonly BundleGoogleBusinessConnectionService $connections,
    ) {}

    /**
     * @return array<string, string> relative path => contents
     */
    public function build(Tenant $tenant): array
    {
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $issues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('location_id')
            ->orderBy('issue_key')
            ->get();

        $rows = $this->truthRows($locations, $issues);
        $predicateCheck = $this->predicateVerification($locations, $issues);

        return [
            'architecture-map.md' => $this->architectureMap($tenant),
            'issues-truth-table.json' => $this->json($rows),
            'issues-truth-table.csv' => $this->csv($rows),
            'predicate-state-verification.json' => $this->json($predicateCheck),
            'value-classification.json' => $this->json($this->classification($rows)),
            'capability-matrix.json' => $this->json($this->capabilityMatrixData($locations, $issues)),
            'capability-matrix.md' => $this->capabilityMatrixMarkdown(),
            'duplicate-overlap-audit.json' => $this->json($this->duplicateOverlapAudit($tenant, $locations, $issues)),
            'prioritization-contract.md' => $this->prioritizationContract(),
            'customer-simulation.md' => $this->customerSimulation($tenant, $locations, $issues, $rows),
            'google-source-notes.md' => $this->googleSourceNotes(),
            'current-ux-forensic.md' => $this->currentUxForensic($locations, $rows),
        ];
    }

    /**
     * Copy the latest Profile Health browser QA screenshots so the archive shows
     * the real current page on desktop, tablet and mobile.
     *
     * @return array<int, string>
     */
    public function copyScreenshots(string $root): array
    {
        $candidates = glob(base_path('.browser-qa/screenshots/google-profile-health-*')) ?: [];
        sort($candidates);
        $runDir = (string) (end($candidates) ?: '');

        if ($runDir === '' || ! File::isDirectory($runDir)) {
            return [];
        }

        $destination = $root.'/step35a/screenshots';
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
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<int, array<string, mixed>>
     */
    public function truthRows($locations, $issues): array
    {
        $rows = [];
        $connectionCache = [];
        $prepared = app(ContentOpportunityPreparedStateResolver::class);

        foreach ($issues as $issue) {
            $location = $locations->firstWhere('id', $issue->location_id);
            $key = (string) $issue->issue_key;
            $classification = self::CLASSIFICATION[$key] ?? [
                'state' => self::STATE_DO_NOT_SURFACE,
                'tier' => self::TIER_ACCESS,
                'group' => 'unknown',
                'reason' => 'Unknown issue key: it must never be materialized again.',
            ];
            $verification = (array) ($issue->verification ?? []);
            $connection = $connectionCache[$issue->location_id] ??= ($location === null
                ? ['connected' => false]
                : $this->connections->forLocation($location));

            $preparedPost = $key === 'publish_google_post' && $location !== null
                ? $this->preparedPostFor($location, $prepared)
                : null;

            $state = $classification['state'];

            if ($key === 'unclaimed_profile' && ($connection['connected'] ?? false) === true) {
                $state = self::STATE_DO_NOT_SURFACE;
            }

            if ($key === 'missing_primary_category' && ($verification['result'] ?? null) === GoogleProfileIssuePredicate::RESULT_FIXED) {
                $state = self::STATE_DO_NOT_SURFACE;
            }

            $rows[] = [
                'issue_id' => (int) $issue->getKey(),
                'location_id' => (int) $issue->location_id,
                'location' => (string) ($location?->name ?? ''),
                'issue_key' => $key,
                'title' => (string) $issue->title,
                'why_it_matters' => (string) $issue->why_it_matters,
                'how_to_fix_summary' => (string) $issue->how_to_fix_summary,
                'status' => (string) $issue->status,
                'status_detail' => $issue->statusDetail(),
                'priority' => (string) $issue->priority,
                'issue_role' => (string) $issue->issue_role,
                'action_capability' => (string) $issue->action_capability,
                'current_destination' => $issue->actionLabel(),
                'first_detected_at' => $this->iso($issue->first_detected_at),
                'last_detected_at' => $this->iso($issue->last_detected_at),
                'last_verified_at' => $this->iso($issue->last_verified_at),
                'resolved_at' => $this->iso($issue->resolved_at),
                'resolution_source' => $issue->resolution_source,
                'predicate_source' => $verification['source'] ?? null,
                'predicate_truth' => $verification['result'] ?? null,
                'predicate_detail' => $verification['detail'] ?? null,
                'trust' => $verification['trust'] ?? null,
                'still_present' => ($verification['exists'] ?? null) === true ? 'yes' : (($verification['exists'] ?? null) === false ? 'no' : 'unknown'),
                'condition_signature' => (string) $issue->condition_signature,
                'fact_basis' => array_values(array_map('strval', (array) ($issue->fact_basis ?? []))),
                'profile_connected' => (bool) ($connection['connected'] ?? false),
                'google_reach' => $preparedPost,
                'proposed_state' => $state,
                'proposed_tier' => $classification['tier'],
                'proposed_group' => $classification['group'],
                'classification_reason' => $classification['reason'],
                'customer_facing_status' => $issue->statusLabel(),
            ];
        }

        return $rows;
    }

    /**
     * Compare the stored verification with a live predicate evaluation.
     *
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function predicateVerification($locations, $issues): array
    {
        $rows = [];
        $mismatches = 0;
        $contradictions = 0;

        foreach ($locations as $location) {
            $locationIssues = $issues->where('location_id', $location->id);

            if ($locationIssues->isEmpty()) {
                continue;
            }

            $evaluations = $this->predicate->evaluateMany($location, $locationIssues->pluck('issue_key')->all());

            foreach ($locationIssues as $issue) {
                $live = $evaluations[(string) $issue->issue_key] ?? null;
                $stored = (array) ($issue->verification ?? []);
                $storedResult = $stored['result'] ?? null;
                $liveResult = is_array($live) ? $live['result'] : null;
                $mismatch = $storedResult !== $liveResult;
                $detailContradicts = $liveResult === GoogleProfileIssuePredicate::RESULT_FIXED
                    && is_array($live)
                    && $this->detailDescribesProblem((string) ($live['detail'] ?? ''));

                if ($mismatch) {
                    $mismatches++;
                }

                if ($detailContradicts) {
                    $contradictions++;
                }

                $rows[] = [
                    'issue_id' => (int) $issue->getKey(),
                    'location_id' => (int) $location->id,
                    'issue_key' => (string) $issue->issue_key,
                    'workflow_status' => (string) $issue->status,
                    'stored_result' => $storedResult,
                    'live_result' => $liveResult,
                    'stored_detail' => $stored['detail'] ?? null,
                    'live_detail' => is_array($live) ? ($live['detail'] ?? null) : null,
                    'live_trust' => is_array($live) ? ($live['trust'] ?? null) : null,
                    'live_source' => is_array($live) ? ($live['source'] ?? null) : null,
                    'stored_vs_live_mismatch' => $mismatch,
                    'fixed_detail_still_describes_the_problem' => $detailContradicts,
                    'condition_signature_is_key_constant' => (string) $issue->condition_signature === $this->keyConstantSignature((string) $issue->issue_key),
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'issues_checked' => count($rows),
                'stored_vs_live_mismatches' => $mismatches,
                'fixed_issues_with_problem_worded_detail' => $contradictions,
                'key_constant_condition_signatures' => count(array_filter($rows, fn (array $row): bool => $row['condition_signature_is_key_constant'])),
            ],
            'rows' => $rows,
        ];
    }

    private function detailDescribesProblem(string $detail): bool
    {
        return (bool) preg_match('/\b(no |not |still |missing|older than|too |only repeats|absent)/i', $detail);
    }

    private function keyConstantSignature(string $issueKey): string
    {
        return hash('sha256', json_encode([$issueKey, []], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function classification(array $rows): array
    {
        $counts = [
            self::STATE_GREPLIO_CAN_HANDLE => 0,
            self::STATE_NEEDS_YOU => 0,
            self::STATE_MONITORING => 0,
            self::STATE_DO_NOT_SURFACE => 0,
        ];
        $groups = [];

        foreach ($rows as $row) {
            $counts[$row['proposed_state']] = ($counts[$row['proposed_state']] ?? 0) + 1;
            $groups[$row['location'].' / '.$row['proposed_group']][] = $row['issue_key'];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'counts' => $counts,
            'one_action_groups' => $groups,
            'proposed_greplio_can_prepare_candidates' => array_values(array_filter(array_map(
                fn (array $row): ?string => in_array($row['issue_key'], ['missing_description', 'missing_services', 'missing_attributes'], true)
                    ? $row['location'].' — '.$row['title']
                    : null,
                $rows,
            ))),
            'note' => 'GREPLIO_CAN_HANDLE counts profile-field work Greplio can perform today. Google Post cadence is handed to the Google Posts workflow instead of becoming a Profile Health task.',
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function currentUxForensic($locations, array $rows): string
    {
        $open = array_values(array_filter($rows, fn (array $row): bool => $row['status'] === GoogleProfileHealthIssueStatus::NEEDS_ACTION));
        $perLocation = [];

        foreach ($locations as $location) {
            $perLocation[(string) $location->name] = count(array_filter($open, fn (array $row): bool => $row['location_id'] === (int) $location->id));
        }

        $whyCounts = array_count_values(array_map(fn (array $row): string => (string) $row['why_it_matters'], $open));
        $repeatedWhy = array_filter($whyCounts, fn (int $count): bool => $count > 1);
        $titles = array_map(fn (array $row): string => (string) $row['title'], $open);

        $lines = [
            '# Current Profile Health UX forensic (Step 35A)',
            '',
            'Measured on the live DEV page and the stored rows (screenshots in `screenshots/`:',
            '01 desktop table, 02-04 drawers, 05 tablet, 06 mobile).',
            '',
            '## Density',
            '',
            '- Open issues on the page: '.count($open).' across '.count($locations).' locations.',
            '- Per location: '.implode(' · ', array_map(
                fn (string $name, int $count): string => $name.' '.$count,
                array_keys($perLocation),
                array_values($perLocation),
            )).'.',
            '- Distinct customer titles: '.count(array_unique($titles)).' for '.count($open).' rows.',
            '- Rows are listed in one flat table; every row carries the same visual weight and',
            '  the same "Open Google" style CTA. There is no primary/secondary hierarchy.',
            '- Repeated identical "Why it matters" sentences: '.(count($repeatedWhy) === 0
                ? 'none'
                : implode(' | ', array_map(fn (string $why, int $count): string => 'x'.$count.' — '.Str::limit($why, 90), array_keys($repeatedWhy), array_values($repeatedWhy)))).'.',
            '',
            '## What the customer sees first',
            '',
            '- The first viewport is a table of issues with Location, Issue, Why it matters,',
            '  How to fix, Detected and Status columns, plus a tab bar (Needs action /',
            '  Resolved / Dismissed / All) and a "Review issue" row action.',
            '- The page reads as a diagnostics queue: the customer is told what is wrong,',
            '  not what Greplio is doing about it.',
            '- Nothing distinguishes "you must act" from "watch this" from "already handled".',
            '- A location with six open issues contributes six equally loud rows.',
            '',
            '## Misleading or low-value patterns',
            '',
            '- `publish_google_post` rows tell the customer to publish a post although',
            '  Greplio already owns that workflow (and for one location already prepared a',
            '  draft), so the same work is asked for twice in two products.',
            '- Verified-fixed rows keep a problem-worded verification detail ("No primary',
            '  category is set", "The last visible post is older than the approved cadence")',
            '  next to a "Verified fixed on Google" status.',
            '- Descriptive wording is unstable across locations (three different titles for',
            '  the same description issue), so the product voice feels generic.',
            '- Cosmetic rows (logo, cover photo) are as prominent as missing contact facts.',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function capabilityMatrixData($locations, $issues): array
    {
        $keys = $issues->pluck('issue_key')->unique()->values()->all();
        $rows = [];

        foreach ($keys as $key) {
            $rows[] = [
                'issue_key' => $key,
                'today' => self::CAPABILITY_MATRIX[$key]['today'] ?? 'unknown',
                'proposed' => self::CAPABILITY_MATRIX[$key]['proposed'] ?? 'DO_NOT_SURFACE',
                'note' => self::CAPABILITY_MATRIX[$key]['note'] ?? '',
                'greplio_can_write_profile_fields' => false,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'greplio_profile_write_capability' => [
                'can_update_google_profile_fields' => false,
                'can_publish_google_posts' => true,
                'can_reply_to_reviews' => true,
                'evidence' => 'Bundle.social exposes teams, channels, review reply and Google Post publishing; no Google Business Profile field update endpoint is implemented in this codebase.',
            ],
            'bundle_connections' => $locations->map(fn (Location $location): array => [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'google_business_connected' => (bool) ($this->connections->forLocation($location)['connected'] ?? false),
            ])->values()->all(),
            'rows' => $rows,
        ];
    }

    private function capabilityMatrixMarkdown(): string
    {
        $lines = [
            '# Capability truth (Step 35A)',
            '',
            'Greplio can publish Google Posts and reply to reviews. It cannot edit Google',
            'Business Profile fields (phone, website, hours, category, description,',
            'services, attributes, photos, logo). Every non-post issue therefore needs the',
            'customer or a deep link into Google; nothing here is invented.',
            '',
            '| Issue | Today | Proposed | Note |',
            '| --- | --- | --- | --- |',
        ];

        foreach (self::CAPABILITY_MATRIX as $key => $row) {
            $lines[] = '| `'.$key.'` | '.$row['today'].' | '.$row['proposed'].' | '.$row['note'].' |';
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @return array<string, mixed>
     */
    private function duplicateOverlapAudit(Tenant $tenant, $locations, $issues): array
    {
        $titles = [];
        $repeatedTitles = [];

        foreach ($issues as $issue) {
            $normalized = mb_strtolower(trim((string) $issue->title));
            $titles[$normalized] = ($titles[$normalized] ?? 0) + 1;
        }

        foreach ($titles as $title => $count) {
            if ($count > 1) {
                $repeatedTitles[] = ['title' => $title, 'count' => $count];
            }
        }

        $keyTitles = [];

        foreach ($issues->groupBy('issue_key') as $key => $group) {
            $keyTitles[(string) $key] = $group->pluck('title')->unique()->values()->all();
        }

        $postOverlap = [];

        foreach ($locations as $location) {
            $postIssues = $issues->where('location_id', $location->id)->where('issue_key', 'publish_google_post');

            if ($postIssues->isEmpty()) {
                continue;
            }

            $prepared = $this->preparedPostFor($location, app(ContentOpportunityPreparedStateResolver::class));
            $linkedDraftIds = ContentIdea::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->whereNotNull('prepared_as_post_id')
                ->pluck('prepared_as_post_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            $postOverlap[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'profile_health_post_issues' => $postIssues->count(),
                'ready_or_scheduled_draft_ids' => array_slice($prepared['ready_draft_ids'], 0, 5),
                'content_idea_linked_draft_ids' => $linkedDraftIds,
                'content_ideas_active' => ContentIdea::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->whereIn('status', ContentIdea::ACTIVE_STATUSES)
                    ->count(),
                'role_decision' => $prepared['draft_ids'] === []
                    ? 'hand off to Google Posts; do not duplicate a posting task'
                    : 'a prepared draft already exists: show it as Greplio handling the profile activity, never as a manual task',
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'repeated_customer_titles' => $repeatedTitles,
            'titles_by_issue_key' => $keyTitles,
            'wording_instability_examples' => array_values(array_filter([
                isset($keyTitles['missing_description']) && count($keyTitles['missing_description']) > 1
                    ? 'missing_description is titled differently for each location: '.implode(' | ', $keyTitles['missing_description'])
                    : null,
                isset($keyTitles['publish_google_post']) && count($keyTitles['publish_google_post']) > 1
                    ? 'publish_google_post is titled differently per location: '.implode(' | ', $keyTitles['publish_google_post'])
                    : null,
                isset($keyTitles['missing_phone']) && count($keyTitles['missing_phone']) > 1
                    ? 'missing_phone also bundles the website in one location: '.implode(' | ', $keyTitles['missing_phone'])
                    : null,
            ])),
            'google_posts_overlap' => $postOverlap,
            'other_workflow_overlaps' => [
                ['workflow' => 'Google Posts', 'overlap' => 'publish_google_post issue duplicates the Google Posts product and its cadence owner.'],
                ['workflow' => 'Content Ideas', 'overlap' => 'the same profile gap can become a content opportunity; Greplio must ask once, in one place.'],
                ['workflow' => 'Local Visibility', 'overlap' => 'LocalVisibilityActionRelevanceGate attaches profile health issues to visibility actions as a target.'],
                ['workflow' => 'Reports', 'overlap' => 'ReportTruthPacketBuilder counts open and resolved profile issues for the weekly report.'],
            ],
        ];
    }

    private function prioritizationContract(): string
    {
        return <<<'MD'
        # Prioritization contract (proposal — not implemented)

        No scores. One primary action per location, at most two secondary items, and
        everything else behind a detail view.

        ## Tiers (highest first)

        1. **Factual correctness** — phone, website, opening hours, a wrong category.
           A customer cannot call, visit or find the business. These are the only
           items allowed to be the single primary action when present.
        2. **Structure** — the category and the factual feature/amenity set that Google
           uses to understand the business.
        3. **Owner access** — verification/ownership questions (medium trust today:
           conditional wording, never an accusation, never primary).
        4. **Profile completeness** — description, services list, attributes. Only the
           owner can confirm the truth; Greplio may prepare the wording.
        5. **Content freshness** — real photos, and Google Post activity (owned by the
           Google Posts workflow, never a Profile Health task).
        6. **Cosmetic** — logo, cover photo. Never primary; may stay MONITORING.

        ## Rules

        - **One customer action per underlying task.** Missing phone and missing
          website are one "contact details" action; missing logo and weak photos are
          one "photos and branding" action.
        - **Primary selection.** Highest tier with a NEEDS_YOU item; tie-break by the
          oldest first_detected_at, then by a stable issue-key order.
        - **Urgency override.** A contradictory factual value (a wrong phone number or
          a wrong set of hours) outranks every completeness item.
        - **No invented relevance.** A condition with no verified upcoming context, such
          as special hours with no known closure, stays MONITORING.
        - **No ranking promises.** Wording may explain customer value only ("customers
          can call you"), never ranking or visibility outcomes.
        - **Quiet when healthy.** A location with nothing above tier 3 shows MONITORING:
          "Profile looks good based on the latest check."
        MD;
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, GoogleProfileHealthIssue>  $issues
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function customerSimulation(Tenant $tenant, $locations, $issues, array $rows): string
    {
        $lines = [
            '# Proposed customer state — '.$tenant->name,
            '',
            'Current rows classified into the future contract. Nothing here is implemented.',
            '',
        ];

        foreach ($locations as $location) {
            $locationRows = array_values(array_filter($rows, fn (array $row): bool => $row['location_id'] === (int) $location->id));
            $open = array_values(array_filter($locationRows, fn (array $row): bool => $row['status'] === GoogleProfileHealthIssueStatus::NEEDS_ACTION));
            $needsYou = array_values(array_filter($open, fn (array $row): bool => $row['proposed_state'] === self::STATE_NEEDS_YOU));
            $monitoring = array_values(array_filter($open, fn (array $row): bool => $row['proposed_state'] === self::STATE_MONITORING));
            $hidden = array_values(array_filter($locationRows, fn (array $row): bool => $row['proposed_state'] === self::STATE_DO_NOT_SURFACE));

            /* One customer action per underlying task: group first, then rank. */
            $groups = [];

            foreach ($needsYou as $row) {
                $groups[$row['proposed_group']]['rows'][] = $row;
                $weight = self::KEY_WEIGHT[$row['issue_key']] ?? 50;
                $candidate = [$row['proposed_tier'], $weight, (string) ($row['first_detected_at'] ?? '')];
                $current = $groups[$row['proposed_group']]['sort'] ?? null;

                if ($current === null || $candidate < $current) {
                    $groups[$row['proposed_group']]['sort'] = $candidate;
                    $groups[$row['proposed_group']]['representative'] = $row;
                }
            }

            uasort($groups, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $primaryGroup = array_key_first($groups);
            $primary = $primaryGroup === null ? null : $groups[$primaryGroup]['representative'];
            $secondaryGroups = array_slice($groups, 1, null, true);
            $primaryRows = $primaryGroup === null ? [] : $groups[$primaryGroup]['rows'];

            $lines[] = '## '.$location->name;
            $lines[] = '';
            $lines[] = '- PRIMARY_STATE: '.($primary === null ? self::STATE_MONITORING : $primary['proposed_state']);

            if ($primary === null) {
                $lines[] = '- PRIMARY_ISSUE_OR_ACTION: nothing — profile looks good based on the latest check';
                $lines[] = '- WHY_IT_MATTERS: no customer-facing gap in the current verified facts';
                $lines[] = '- WHAT_GREPLIO_CAN_DO: keep checking the profile automatically';
                $lines[] = '- WHAT_CUSTOMER_MUST_DO: nothing';
            } else {
                $lines[] = '- PRIMARY_ISSUE_OR_ACTION: '.(self::GROUP_LABELS[$primaryGroup] ?? $primary['title']).' (`'.$primary['issue_key'].'`)';
                $lines[] = '- WHY_IT_MATTERS: '.$primary['why_it_matters'];
                $lines[] = '- WHAT_GREPLIO_CAN_DO: '.implode(' + ', array_map(fn (array $row): string => $this->proposedGreplioAction($row['issue_key']), $primaryRows));
                $lines[] = '- WHAT_CUSTOMER_MUST_DO: '.implode(' + ', array_map(fn (array $row): string => $this->proposedCustomerAction($row['issue_key']), $primaryRows));
            }

            $lines[] = '- SECONDARY_ISSUES: '.($secondaryGroups === []
                ? 'none'
                : implode(' | ', array_map(
                    fn (string $group): string => self::GROUP_LABELS[$group] ?? $group,
                    array_keys($secondaryGroups),
                )));
            $lines[] = '- WHAT_IS_HIDDEN_AS_NOISE: '.($hidden === []
                ? 'none'
                : implode(' | ', array_map(fn (array $row): string => $row['issue_key'].' — '.$row['classification_reason'], $hidden)));
            $lines[] = '- VERIFICATION_PLAN: '.($monitoring === []
                ? 're-check the primary item against the verified profile facts after the customer acts'
                : 'keep '.implode(', ', array_map(fn (array $row): string => $row['issue_key'], $monitoring)).' in monitoring; re-check on every profile sync');
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function proposedGreplioAction(string $issueKey): string
    {
        return match ($issueKey) {
            'missing_description' => 'prepare the description wording for the customer to confirm and paste',
            'missing_services', 'missing_attributes' => 'prepare the list/checklist from the customer-confirmed facts',
            'missing_phone', 'missing_website', 'missing_hours', 'missing_primary_category' => 'deep-link straight to the exact Google Business Profile screen and re-check afterwards',
            'weak_photos' => 'explain what photo types are worth adding and re-check afterwards',
            'missing_logo', 'missing_cover_photo' => 'nothing beyond a secondary reminder',
            'unclaimed_profile' => 'confirm the access state before asking the customer to do anything',
            default => 'keep monitoring',
        };
    }

    private function proposedCustomerAction(string $issueKey): string
    {
        return match ($issueKey) {
            'missing_phone' => 'confirm/add the correct phone number in Google',
            'missing_website' => 'confirm/add the correct website link in Google',
            'missing_hours' => 'confirm the opening hours in Google',
            'missing_primary_category' => 'confirm the business category in Google',
            'missing_description' => 'confirm the prepared wording and paste it into Google',
            'missing_services' => 'confirm which services are genuinely offered',
            'missing_attributes' => 'confirm which features genuinely apply',
            'weak_photos' => 'add real photos in Google',
            'missing_logo', 'missing_cover_photo' => 'optional: add a logo or cover photo',
            'unclaimed_profile' => 'confirm whether you already manage this profile',
            default => 'nothing',
        };
    }

    private function googleSourceNotes(): string
    {
        $playbook = app(GoogleProfilePlaybookService::class);
        $active = $playbook->active();
        $summary = $playbook->summary();
        $lines = [
            '# Official Google guidance used (Step 35A)',
            '',
            'Authority: official Google Business Profile Help pages only. The frozen,',
            'refreshed pack is `GoogleProfilePlaybook` (version '.($summary['version'] ?? 'n/a').',',
            'refreshed '.($summary['refreshed_at'] ?? 'n/a').'). Raw pages are never stored',
            'and no per-location web search happens.',
            '',
            '## Sources in the active pack',
        ];

        foreach ((array) ($active['sources'] ?? []) as $source) {
            $lines[] = '- ['.($source['title'] ?? 'Google source').']('.($source['url'] ?? '').') — sections: '.implode(', ', (array) ($source['sections'] ?? []));
        }

        $lines[] = '';
        $lines[] = '## Google-supported factual requirements (used by the predicates)';
        $lines[] = '';
        $lines[] = '- Businesses must keep contact details, hours and business information accurate.';
        $lines[] = '- Special hours exist for holidays, seasonal changes and closures.';
        $lines[] = '- Categories describe the business; the most specific accurate one is expected.';
        $lines[] = '- Services and attributes let customers see what applies to the business.';
        $lines[] = '- Photos and a logo help customers recognise the business.';
        $lines[] = '- Posts are a way to share current information.';
        $lines[] = '';
        $lines[] = '## Not used (industry folklore / unsupported)';
        $lines[] = '';
        $lines[] = '- No claim that any single field "improves ranking", "boosts visibility" or';
        $lines[] = '  "guarantees" anything. The plan engine already scans for and drops ranking';
        $lines[] = '  claims (see the capability audit in the stored plans).';
        $lines[] = '- No keyword-density advice, no review-gating advice, no incentive claims.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function architectureMap(Tenant $tenant): string
    {
        return <<<MD
        # Profile Health architecture (Step 35A, tenant {$tenant->name})

        ```
        provider/profile data
          DataForSeoBusinessProfileProvider / DataForSeoBusinessUpdatesProvider
          -> BusinessProfileSyncService (per location, daily)
             -> BusinessProfileSnapshot (verified_profile.* facts)
        normalization
          GoogleProfileFactsBuilder (verified_profile, greplio_observed, warnings, fingerprint)
        issue detection
          AnalyzeGoogleProfileManagerJob -> GoogleProfileManagerIntelligenceEngine
            (prompt google-profile-manager:v2, GreplioAiRouter, playbook hash)
          -> GoogleProfileManagerAnalysis (top_action / other_actions / capability audit)
        issue persistence
          GoogleProfileHealthIssueMaterializer -> GoogleProfileHealthIssue
        predicate verification
          GoogleProfileIssuePredicate (deterministic, verified facts only)
        status lifecycle
          GoogleProfileHealthIssueWorkflowService (resolve / dismiss / reopen by a human)
        customer page
          Filament\\Dashboard\\Pages\\GoogleProfileHealth (tabs + table + drawer)
        action destinations
          GoogleProfileFixPathCatalog -> Open Google deep link / Create Google Post / needs details
        automatic or prepared workflows
          Google Posts (BundleGooglePostPublisher) for the post cadence only
        verification / recheck
          materializer verifyAgainstFacts on every successful analysis; predicate result
          decides verified_fixed / reopened
        ```

        ## Confirmations

        - **Data providers:** DataForSEO business-profile + business-updates providers; a
          per-location `BusinessProfileSnapshot` is the verified fact source.
        - **Freshness:** `BusinessProfileSyncService` dispatches
          `AnalyzeGoogleProfileManagerJob` after a sync; the analysis is
          fingerprint-stable (facts + playbook hash + prompt version).
        - **Idempotence:** stable identity tenant + location + issue_key; a refreshed plan
          updates the same row; `condition_signature` is meant to gate dismissal reopening.
        - **Scheduler:** the profile sync runs in `greplio:monitor-daily` (daily 02:00);
          `greplio:check-dataforseo-business-profile-tasks` polls every 5 minutes;
          `greplio:google-profile-health:queue-stale` and `:materialize` are **not**
          scheduled and are manual backfills.
        - **Queue:** `AnalyzeGoogleProfileManagerJob` on redis-intelligence /
          `profile-intelligence` (Horizon supervisor-intelligence).
        - **AI:** yes — the plan (prioritisation, wording, capability request) is one
          DeepSeek call per stale location; the predicates and the lifecycle are 0 AI.
        - **Provider calls on render:** none. The page reads stored rows only.
        - **Resolve / reopen:** a human resolve/dismiss is stored; the predicate decides
          "still present"; a still-detected resolved issue is reopened with a reason.
        - **Other consumers:** Local Visibility (`LocalVisibilityActionRelevanceGate`),
          Reports (`ReportTruthPacketBuilder`), Content Ideas
          (`ContentOpportunityFactsBuilder` profile gaps).
        MD;
    }

    /**
     * @return array{draft_ids: array<int, int>, ready_draft_ids: array<int, int>}
     */
    private function preparedPostFor(Location $location, ContentOpportunityPreparedStateResolver $resolver): array
    {
        $draftIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $resolver->postIsReal($post) && $resolver->hasUsableCopy($post))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $readyIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', ['ready', 'scheduled'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $resolver->hasUsableCopy($post))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        return ['draft_ids' => $draftIds, 'ready_draft_ids' => $readyIds];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $columns = array_keys($rows[0]);
        $lines = [implode(',', array_map(fn (string $column): string => '"'.$column.'"', $columns))];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = $row[$column] ?? '';

                if (is_array($value)) {
                    $value = implode(' | ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : json_encode($item), $value));
                }

                $cells[] = '"'.str_replace('"', '""', (string) $value).'"';
            }

            $lines[] = implode(',', $cells);
        }

        return implode("\n", $lines)."\n";
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : (string) (is_object($value) && method_exists($value, 'toIso8601String')
            ? $value->toIso8601String()
            : $value);
    }
}
