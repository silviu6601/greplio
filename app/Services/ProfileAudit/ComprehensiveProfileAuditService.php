<?php

namespace App\Services\ProfileAudit;

use App\Constants\EvidenceState;
use App\Models\ProfileSnapshot;
use App\Services\ProfileOptimization\DescriptionPreparationService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class ComprehensiveProfileAuditService
{
    public function __construct(
        private readonly ProfileCapabilityRegistry $registry,
        private readonly ControlledWebsiteCollector $websites,
        private readonly DescriptionPreparationService $descriptions,
        private readonly ServiceDiscoveryService $services,
        private readonly AttributeOpportunityService $attributes,
        private readonly DeterministicAuditEvaluator $deterministic,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    public function connected(ProfileSnapshot $authorized, array $facts = [], ?ProfileSnapshot $public = null): array
    {
        $profile = (array) $authorized->normalized;
        $website = $this->websites->collect(data_get($profile, 'website'));

        return $this->audit(
            profile: $profile,
            capabilityMatrix: (array) $authorized->capability_matrix,
            facts: $facts,
            website: $website,
            mode: 'connected',
            observedAt: $authorized->captured_at,
            publicObservation: $public?->identity_match_status === 'matched' ? (array) $public->normalized : null,
        );
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    public function public(array $business, array $facts = []): array
    {
        $profile = [
            ...$business,
            'business_name' => $business['business_name'] ?? null,
            'description' => $business['description'] ?? null,
            'website' => $business['website'] ?? null,
            'primary_phone' => $business['phone'] ?? null,
            'primary_category' => ['displayName' => $business['category'] ?? null],
            'address' => $business['address'] ?? null,
            'coordinates' => $business['location'] ?? null,
            'regular_hours' => $business['work_hours'] ?? null,
            'service_items' => $business['services'] ?? [],
            'media_count' => $business['total_photos'] ?? null,
            'current_attributes' => $business['current_attributes'] ?? [],
            'available_attributes' => $business['available_attributes'] ?? [],
        ];
        $website = $this->websites->collect(data_get($profile, 'website'));

        return $this->audit(
            profile: $profile,
            capabilityMatrix: (array) ($business['capability_matrix'] ?? ['public_observation' => 'available']),
            facts: $facts,
            website: $website,
            mode: 'public',
            observedAt: now(),
            publicObservation: $business,
        );
    }

    /**
     * Compact audit evidence for a bounded AI call. The full ledger remains
     * persisted outside the prompt.
     *
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    public function promptPayload(array $audit): array
    {
        $coverage = collect((array) ($audit['coverage_ledger'] ?? []))
            ->filter(fn (array $row): bool => ! in_array($row['evaluation'] ?? null, ['already_appropriate', 'no_meaningful_action_required'], true)
                || ! in_array($row['capability_state'] ?? null, ['supported'], true))
            ->map(fn (array $row): array => [
                'capability_id' => $row['capability_id'] ?? null,
                'section' => $row['section'] ?? null,
                'observed_state' => $row['observed_state'] ?? null,
                'capability_state' => $row['capability_state'] ?? null,
                'evaluation' => $row['evaluation'] ?? null,
                'reason' => $row['reason'] ?? null,
            ])
            ->values()
            ->all();
        $website = (array) ($audit['website_evidence'] ?? []);
        $website['pages'] = collect((array) ($website['pages'] ?? []))
            ->take(4)
            ->map(fn (array $page): array => [
                'url' => $page['url'] ?? null,
                'title' => $page['title'] ?? null,
                'headings' => $page['headings'] ?? [],
                'text' => mb_substr((string) ($page['text'] ?? ''), 0, 1800),
                'evidence_key' => $page['evidence_key'] ?? null,
                'observed_at' => $page['observed_at'] ?? null,
            ])
            ->all();

        return [
            'registry_version' => $audit['registry_version'] ?? null,
            'coverage_summary' => $audit['coverage_summary'] ?? [],
            'section_analysis' => $audit['section_analysis'] ?? [],
            'coverage_ledger' => $coverage,
            'coverage_exceptions' => $coverage,
            'deterministic_opportunities' => $audit['opportunities'] ?? [],
            'service_opportunities' => $audit['service_opportunities'] ?? [],
            'service_inventory' => $audit['service_inventory'] ?? [],
            'field_capability_matrix' => $audit['profile_field_matrix'] ?? [],
            'attribute_opportunities' => $audit['attribute_opportunities'] ?? [],
            'evidence_graph' => $this->compactEvidenceGraph((array) ($audit['evidence_graph'] ?? [])),
            'website_evidence' => $website,
            'limitations' => $audit['limitations'] ?? [],
        ];
    }

    /**
     * Build the canonical evidence graph consumed by the deterministic
     * evaluator. State is assigned with source-specific semantics: a failed
     * retrieval never becomes confirmed_empty, and a missing collection field
     * is unknown rather than an empty collection.
     *
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, array<string, mixed>>
     */
    private function canonicalEvidence(array $profile, ?array $publicObservation, string $mode, mixed $observedAt): array
    {
        $public = $publicObservation ?? ($mode === 'public' ? $profile : []);
        $identity = $this->identity((string) ($public['place_id'] ?? ''), (string) ($public['cid'] ?? ''));
        $provider = $mode === 'connected' ? 'dataforseo' : 'dataforseo';
        $items = [];
        $observedAtString = $this->timestamp($observedAt);

        $add = function (string $key, mixed $value, string $state, string $completeness = 'unknown') use (&$items, $identity, $provider, $observedAtString): void {
            $items[$key] = [
                'evidence_id' => substr(hash('sha256', $identity.'|'.$provider.'|'.$key.'|'.json_encode($value)), 0, 24),
                'evidence_key' => $key,
                'state' => $state,
                'value' => $value,
                'business_identity' => $identity,
                'provider' => $provider,
                'snapshot_id' => null,
                'observed_at' => $observedAtString,
                'fresh_until' => null,
                'completeness' => $completeness,
            ];
        };

        $scalar = function (string $key, mixed $value) use ($add): void {
            if ($value === null || $value === '') {
                $add($key, $value, EvidenceState::CONFIRMED_EMPTY->value, 'complete');

                return;
            }

            if ($value === 0 || $value === '0') {
                $add($key, $value, EvidenceState::EXPLICIT_ZERO->value, 'complete');

                return;
            }

            $add($key, $value, EvidenceState::OBSERVED->value, 'complete');
        };

        $scalar('profile.business_name', $public['business_name'] ?? $public['title'] ?? null);
        $scalar('profile.category', $public['category'] ?? data_get($profile, 'primary_category.displayName') ?? null);
        $scalar('profile.address', $public['address'] ?? data_get($profile, 'address') ?? null);
        $scalar('profile.phone', $public['phone'] ?? data_get($profile, 'primary_phone') ?? null);
        $scalar('profile.website', $public['website'] ?? $public['url'] ?? data_get($profile, 'website') ?? null);
        $scalar('profile.description', $public['description'] ?? data_get($profile, 'description') ?? null);
        $scalar('profile.total_photos', $public['total_photos'] ?? data_get($profile, 'media_count') ?? null);
        $scalar('profile.logo', $public['logo'] ?? null);

        $description = $public['description'] ?? data_get($profile, 'description') ?? null;
        $add('profile.description_length', is_string($description) ? mb_strlen($description) : null,
            is_string($description) ? EvidenceState::OBSERVED->value : EvidenceState::UNKNOWN->value,
            is_string($description) ? 'complete' : 'unknown');

        $votesCount = data_get($public, 'rating.votes_count') ?? $public['review_count'] ?? null;
        $scalar('profile.rating.votes_count', $votesCount);
        $scalar('profile.website_domain', $this->websiteDomain($public['website'] ?? $public['url'] ?? data_get($profile, 'website') ?? null));

        $workHours = $public['work_hours'] ?? null;
        $add('profile.work_hours', $workHours,
            $workHours === null ? EvidenceState::UNKNOWN->value : EvidenceState::OBSERVED->value,
            $workHours === null ? 'unknown' : 'complete');
        $add('profile.hours_all_day_every_day', $this->looksLikeAllDayEveryDay((array) $workHours), EvidenceState::OBSERVED->value, 'complete');

        $additional = $public['additional_categories'] ?? null;
        $add('profile.additional_categories', $additional ?? [],
            $additional === null ? EvidenceState::UNKNOWN->value : ($additional === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value),
            $additional === null ? 'unknown' : 'complete');

        $categoryIds = $public['category_ids'] ?? null;
        $add('profile.category_ids', $categoryIds ?? [],
            $categoryIds === null ? EvidenceState::UNKNOWN->value : ($categoryIds === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value),
            $categoryIds === null ? 'unknown' : 'complete');

        $accessibility = data_get($public, 'attributes.available_attributes.accessibility')
            ?? data_get($public, 'available_attributes.accessibility');
        $availableAttributes = $accessibility ?? [];
        $add('profile.wheelchair_accessible', $accessibility,
            $accessibility === null ? EvidenceState::UNKNOWN->value : ($accessibility === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value),
            'complete');
        $add('profile.available_attributes', $availableAttributes,
            $availableAttributes === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value,
            'complete');

        $authorizedServices = data_get($profile, 'service_items');
        $add('authorized.service_items', $authorizedServices ?? [],
            $authorizedServices === null ? EvidenceState::UNKNOWN->value : ($authorizedServices === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value),
            $authorizedServices === null ? 'unknown' : 'complete');
        $add('authorized.service_descriptions', is_array($authorizedServices) ? array_values(array_filter(array_map(
            fn (mixed $service): ?string => is_array($service) ? ($service['description'] ?? $service['proposed_description'] ?? null) : null,
            (array) $authorizedServices,
        ))) : [], is_array($authorizedServices) && $authorizedServices !== [] ? EvidenceState::OBSERVED->value : EvidenceState::UNKNOWN->value, 'complete');

        $servicesList = is_array($public['services'] ?? null) ? $public['services'] : [];
        $currencies = collect($servicesList)
            ->map(fn (mixed $service): mixed => is_array($service) ? data_get($service, 'price.currency') : null)
            ->filter()
            ->unique()
            ->values();
        $missingServiceDescriptions = collect($servicesList)
            ->filter(fn (mixed $service): bool => is_array($service)
                && blank($service['snippet'] ?? null)
                && blank($service['description'] ?? null))
            ->values()
            ->all();
        $add('profile.services', $servicesList,
            $servicesList === [] ? EvidenceState::CONFIRMED_EMPTY->value : EvidenceState::OBSERVED->value,
            'partial');
        $add('profile.services.currency_inconsistent', $currencies->count() > 1, EvidenceState::OBSERVED->value, 'complete');
        $add('profile.services_missing_description', $missingServiceDescriptions, EvidenceState::OBSERVED->value, 'complete');

        $distribution = (array) ($public['rating_distribution'] ?? []);
        $distributionSum = collect($distribution)->filter(fn (mixed $count): bool => is_numeric($count))->sum();
        $add('profile.rating.distribution_reconciles', is_numeric($votesCount) && $distribution !== []
            && (int) $distributionSum === (int) $votesCount, EvidenceState::OBSERVED->value, 'complete');

        $scalar('profile.feature_id', $public['feature_id'] ?? null);
        $scalar('profile.contact_url', $public['contact_url'] ?? null);
        $scalar('profile.book_online_url', $public['book_online_url'] ?? null);
        $scalar('profile.main_image', $public['main_image'] ?? null);
        $add('profile.people_also_search', (array) ($public['people_also_search'] ?? []),
            ($public['people_also_search'] ?? null) === null ? EvidenceState::UNKNOWN->value : EvidenceState::OBSERVED->value,
            'partial');
        $add('profile.popular_times', $public['popular_times'] ?? null,
            ($public['popular_times'] ?? null) === null ? EvidenceState::UNKNOWN->value : EvidenceState::OBSERVED->value,
            'complete');

        $add('authorized.category', data_get($profile, 'primary_category.displayName') ?? data_get($profile, 'primary_category.name') ?? null,
            EvidenceState::OBSERVED->value, 'complete');
        $add('authorized.website', data_get($profile, 'website') ?? null,
            data_get($profile, 'website') ? EvidenceState::OBSERVED->value : EvidenceState::UNKNOWN->value, 'complete');
        $add('authorized.website_domain', $this->websiteDomain(data_get($profile, 'website') ?? null),
            data_get($profile, 'website') ? EvidenceState::OBSERVED->value : EvidenceState::UNKNOWN->value, 'complete');
        $add('authorized.regular_hours', data_get($profile, 'regular_hours') ?? null,
            data_get($profile, 'regular_hours') ? EvidenceState::OBSERVED->value : EvidenceState::UNKNOWN->value, 'complete');

        return $items;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function auditContext(array $profile, ?array $publicObservation, string $mode): array
    {
        $public = $publicObservation ?? ($mode === 'public' ? $profile : []);
        $context = [
            'business_identity' => $this->identity((string) ($public['place_id'] ?? ''), (string) ($public['cid'] ?? '')),
        ];

        if ($mode === 'connected') {
            $serviceArea = data_get($profile, 'serviceArea');
            $serviceAreaBusiness = is_array($serviceArea) || filled($serviceArea);
            $context['service_area_business'] = $serviceAreaBusiness;
            $context['has_customer_facing_premises'] = ! $serviceAreaBusiness;
            $context['has_services'] = filled(data_get($profile, 'service_items')) || (bool) data_get($profile, 'metadata.canModifyServiceList');
        }

        return $context;
    }

    private function identity(string $placeId, string $cid): string
    {
        if ($placeId !== '') {
            return 'place:'.$placeId;
        }

        return $cid !== '' ? 'cid:'.$cid : '';
    }

    private function websiteDomain(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower(preg_replace('/^www\./', '', $host) ?? '') : null;
    }

    private function timestamp(mixed $value): ?string
    {
        if ($value instanceof Carbon) {
            return $value->toIso8601String();
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $capabilityMatrix
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $website
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function audit(
        array $profile,
        array $capabilityMatrix,
        array $facts,
        array $website,
        string $mode,
        mixed $observedAt,
        ?array $publicObservation,
    ): array {
        $definitions = $this->registry->definitionsFor($profile, $mode);
        $evidence = $this->evidence($profile, $capabilityMatrix, $facts, $website, $mode, $observedAt, $publicObservation);
        $deterministicFindings = $this->deterministic->evaluateAll(
            $this->canonicalEvidence($profile, $publicObservation, $mode, $observedAt),
            $this->auditContext($profile, $publicObservation, $mode),
            $observedAt instanceof Carbon ? $observedAt : null,
        );
        $coverage = [];
        $opportunities = [];
        $attributeMap = $this->currentAttributeMap((array) data_get($profile, 'current_attributes', []));

        foreach ($definitions as $id => $definition) {
            $row = $this->coverageRow($id, $definition, $profile, $capabilityMatrix, $attributeMap, $mode);
            $coverage[] = $row;
            $opportunity = $this->deterministicOpportunity($row, $profile, $facts, $website, $mode);

            if ($opportunity !== null) {
                $opportunities[] = $opportunity;
                $coverage[array_key_last($coverage)]['evaluation'] = $opportunity['status'];
                $coverage[array_key_last($coverage)]['quality_evaluated'] = true;
                $coverage[array_key_last($coverage)]['improvement_possible'] = true;
                $coverage[array_key_last($coverage)]['requires_confirmation'] = (bool) $opportunity['requires_customer_input'];
                $coverage[array_key_last($coverage)]['action_supported'] = filled($opportunity['action_key'] ?? null);
                $coverage[array_key_last($coverage)]['reason'] = $opportunity['why_it_matters'];
                $coverage[array_key_last($coverage)]['evidence_keys'] = $opportunity['evidence_keys'];
            }
        }

        $serviceDiscovery = $this->services->discover(
            $profile,
            $facts,
            $website,
            $this->keywordEvidence($profile),
            [],
        );
        $serviceInventory = [
            ...$serviceDiscovery,
            'primary_category' => data_get($profile, 'primary_category.displayName', data_get($profile, 'category')),
            'confirmed_offerings' => collect((array) ($serviceDiscovery['services'] ?? []))
                ->whereIn('status', ['not_evaluated', 'existing_appropriate', 'missing', 'needs_improvement'])
                ->map(fn (array $service): array => [
                    'id' => $service['id'],
                    'name' => $service['name'],
                    'description' => $service['description'] ?? null,
                    'proposed_description' => $service['proposed_description'] ?? null,
                    'status' => $service['status'],
                    'evidence' => $service['evidence'] ?? [],
                ])
                ->values()
                ->all(),
            'candidate_offerings' => collect((array) ($serviceDiscovery['services'] ?? []))
                ->whereIn('status', ['possible_confirmation', 'market_opportunity'])
                ->map(fn (array $service): array => [
                    'id' => $service['id'],
                    'name' => $service['name'],
                    'description' => $service['description'] ?? null,
                    'proposed_description' => $service['proposed_description'] ?? null,
                    'status' => $service['status'],
                    'evidence' => $service['evidence'] ?? [],
                ])
                ->values()
                ->all(),
        ];
        $serviceOpportunities = (array) ($serviceDiscovery['services'] ?? []);
        $fieldMatrix = $this->fieldMatrix($definitions, $coverage);
        $attributeOpportunities = $this->attributes->opportunities(
            (array) data_get($profile, 'available_attributes', []),
            (array) data_get($profile, 'current_attributes', []),
            [
                'business_name' => data_get($profile, 'business_name'),
                'category' => data_get($profile, 'primary_category.displayName', data_get($profile, 'primary_category')),
                'website_text' => collect((array) ($website['pages'] ?? []))->pluck('text')->implode(' '),
            ],
        );

        foreach ($serviceOpportunities as $service) {
            if (! in_array($service['status'] ?? null, ['missing', 'possible_confirmation', 'needs_improvement'], true)) {
                continue;
            }

            // Website-derived candidates are semantic raw material for the AI,
            // not deterministic actions. They stay in service_opportunities for
            // the AI to classify and prepare, rather than becoming a raw
            // confirmation question in either audit mode.
            if (($service['status'] ?? null) === 'possible_confirmation') {
                continue;
            }

            $opportunities[] = $this->serviceOpportunity($service);
        }

        foreach (array_slice((array) ($attributeOpportunities['questions'] ?? []), 0, 8) as $question) {
            $opportunities[] = $this->attributeOpportunity($question);
        }

        $sectionAnalysis = collect($coverage)
            ->groupBy('section')
            ->map(fn ($rows, string $section): array => [
                'section' => $section,
                'assessed' => $rows->count(),
                'observed' => $rows->where('observed_state', 'observed')->count(),
                'explicit_empty' => $rows->where('observed_state', 'explicit_empty')->count(),
                'not_set' => $rows->where('observed_state', 'not_set')->count(),
                'unknown' => $rows->where('observed_state', 'unknown')->count(),
                'unsupported' => $rows->whereIn('capability_state', ['unsupported', 'not_implemented', 'retired'])->count(),
                'deprecated' => $rows->where('capability_state', 'deprecated')->count(),
                'needs_confirmation' => $rows->where('evaluation', 'needs_confirmation')->count(),
                'improvement_identified' => $rows->where('evaluation', 'improvement_identified')->count(),
                'quality_evaluated' => $rows->where('quality_evaluated', true)->count(),
                'quality_not_evaluated' => $rows->where('evaluation', 'quality_not_evaluated')->count(),
                'no_meaningful_action' => $rows->whereIn('evaluation', ['already_appropriate', 'no_meaningful_action_required', 'not_applicable'])->count(),
            ])
            ->values()
            ->all();
        $assessed = count($coverage);
        $observed = collect($coverage)->whereIn('observed_state', ['observed', 'explicit_empty', 'not_set'])->count();
        $unknown = collect($coverage)->where('observed_state', 'unknown')->count();
        $catalogueStates = collect($capabilityMatrix)->only([
            'available_attributes',
            'available_attributes_pagination',
            'media_pagination',
            'service_list',
            'category_catalog',
        ])->values();
        $discoveryComplete = ! $catalogueStates->contains(
            fn ($state): bool => in_array($state, ['failed', 'partial', 'documented_unverified'], true),
        );

        return [
            'registry_version' => $this->registry->version(),
            'deterministic_rule_version' => config('profile_audit.rules_version'),
            'mode' => $mode,
            'evidence_graph' => $evidence,
            'deterministic_findings' => $deterministicFindings,
            'website_evidence' => $website,
            'service_inventory' => $serviceInventory,
            'profile_field_matrix' => $fieldMatrix,
            'coverage_ledger' => array_values($coverage),
            'section_analysis' => $sectionAnalysis,
            'coverage_summary' => [
                'eligible_definitions' => $definitions === [] ? 0 : count($definitions),
                'assessed_definitions' => $assessed,
                'observed_or_explicit_state' => $observed,
                'unknown_definitions' => $unknown,
                'quality_evaluated_definitions' => collect($coverage)->where('quality_evaluated', true)->count(),
                'quality_not_evaluated_definitions' => collect($coverage)->where('evaluation', 'quality_not_evaluated')->count(),
                'numerator' => $observed,
                'denominator' => max(0, count($definitions)),
                'discovery_complete' => $discoveryComplete,
                'catalogue_pages_complete' => ! $catalogueStates->contains(
                    fn ($state): bool => in_array($state, ['failed', 'partial'], true),
                ),
                'by_section' => $sectionAnalysis,
            ],
            'opportunities' => $opportunities,
            'service_opportunities' => $serviceOpportunities,
            'attribute_opportunities' => $attributeOpportunities,
            'limitations' => array_values(array_unique([
                ...(array) ($website['limitations'] ?? []),
                'Coverage describes definitions assessed, not a profile quality score.',
                'Observed or configured values are not automatically high-quality; quality_not_evaluated requires semantic assessment or independent evidence.',
                $discoveryComplete
                    ? 'The available provider catalogue discovery completed without a known pagination failure.'
                    : 'One or more provider catalogues were partial or unverified, so coverage is incomplete.',
                $mode === 'public'
                    ? 'Public observations cannot confirm private management fields or ownership.'
                    : 'Provider content remains subject to the shared retention policy.',
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $capabilityMatrix
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $website
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, array<string, mixed>>
     */
    private function evidence(
        array $profile,
        array $capabilityMatrix,
        array $facts,
        array $website,
        string $mode,
        mixed $observedAt,
        ?array $publicObservation,
    ): array {
        $evidence = [];

        foreach ($profile as $key => $value) {
            $prefix = $mode === 'connected' ? 'authorized_profile' : 'public_observation';
            $evidence[$prefix.'.'.$key] = $this->evidenceItem(
                $prefix.'.'.$key,
                $value,
                $mode === 'connected' ? 'authorized_google' : 'public_observation',
                $mode === 'connected' ? 'google_location_profile' : 'dataforseo_business_detail',
                $mode === 'connected' ? 'provider_management_read' : 'public_observation',
                $observedAt,
            );
        }

        foreach ($mode === 'connected' ? ($publicObservation ?? []) : [] as $key => $value) {
            $evidence['public_observation.'.$key] = $this->evidenceItem(
                'public_observation.'.$key,
                $value,
                'public_observation',
                'dataforseo_business_detail',
                'public_observation',
                $observedAt,
            );
        }

        foreach ($facts as $fact) {
            if (! is_array($fact) || blank($fact['key'] ?? null)) {
                continue;
            }

            $key = 'business_fact.'.$fact['key'];
            $evidence[$key] = $this->evidenceItem(
                $key,
                $fact['value'] ?? null,
                (string) ($fact['source_type'] ?? 'unknown'),
                (string) ($fact['source_reference'] ?? ''),
                (string) ($fact['verification_status'] ?? 'unknown'),
                $fact['observed_at'] ?? $observedAt,
                $fact['fresh_until'] ?? null,
            );
        }

        foreach ($capabilityMatrix as $key => $state) {
            $evidence['capability_matrix.'.$key] = $this->evidenceItem(
                'capability_matrix.'.$key,
                $state,
                'provider_capability',
                'provider_capability_probe',
                'capability_state',
                $observedAt,
            );
        }

        foreach ((array) ($website['pages'] ?? []) as $page) {
            $key = (string) ($page['evidence_key'] ?? '');

            if ($key === '') {
                continue;
            }

            $evidence[$key] = $this->evidenceItem(
                $key,
                [
                    'title' => $page['title'] ?? '',
                    'headings' => $page['headings'] ?? [],
                    'text' => $page['text'] ?? '',
                ],
                'business_website',
                (string) ($page['url'] ?? ''),
                'public_business_claim',
                $page['observed_at'] ?? $observedAt,
                $page['fresh_until'] ?? null,
                $page['content_hash'] ?? null,
            );
        }

        $currentAttributes = $this->currentAttributeMap((array) data_get($profile, 'current_attributes', []));

        foreach ($currentAttributes as $name => $value) {
            $key = 'authorized_profile.attribute.'.substr(hash('sha256', $name), 0, 16);
            $evidence[$key] = $this->evidenceItem(
                $key,
                $value,
                'authorized_google',
                $name,
                'provider_management_read',
                $observedAt,
            );
        }

        return $evidence;
    }

    /**
     * @param  array<string, array<string, mixed>>  $graph
     * @return array<string, array<string, mixed>>
     */
    private function compactEvidenceGraph(array $graph): array
    {
        return collect($graph)
            ->map(function (array $item): array {
                $key = (string) ($item['evidence_key'] ?? '');
                $value = $item['value'] ?? null;

                if ($key === 'authorized_profile.available_attributes') {
                    $value = ['definition_count' => is_array($value) ? count($value) : 0];
                } elseif ($key === 'authorized_profile.media_items' && is_array($value)) {
                    $value = collect($value)
                        ->groupBy(fn (array $media): string => (string) data_get($media, 'locationAssociation.category', 'UNSPECIFIED'))
                        ->map->count()
                        ->all();
                } elseif (! str_starts_with($key, 'website.') && ! str_starts_with($key, 'business_fact.')) {
                    if (is_array($value)) {
                        $value = mb_substr(json_encode($value, JSON_THROW_ON_ERROR), 0, 700);
                    } elseif (is_string($value)) {
                        $value = mb_substr($value, 0, 500);
                    }
                }

                return [
                    'evidence_id' => $item['evidence_id'] ?? null,
                    'evidence_key' => $key,
                    'state' => $item['state'] ?? 'unknown',
                    'value' => $value,
                    'source_class' => $item['source_class'] ?? null,
                ];
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function evidenceItem(
        string $key,
        mixed $value,
        string $sourceClass,
        string $reference,
        string $authority,
        mixed $observedAt,
        mixed $freshUntil = null,
        ?string $contentHash = null,
    ): array {
        return [
            'evidence_id' => substr(hash('sha256', $key.'|'.json_encode($value)), 0, 24),
            'evidence_key' => $key,
            'value' => $value,
            'state' => $value === null || $value === [] || $value === '' ? 'explicit_empty' : 'observed',
            'source_class' => $sourceClass,
            'source_reference' => $reference,
            'authority' => $authority,
            'observed_at' => is_object($observedAt) && method_exists($observedAt, 'toIso8601String')
                ? $observedAt->toIso8601String()
                : $observedAt,
            'fresh_until' => is_object($freshUntil) && method_exists($freshUntil, 'toIso8601String')
                ? $freshUntil->toIso8601String()
                : $freshUntil,
            'retention_class' => $sourceClass === 'business_website' ? 'website_content' : 'provider_content',
            'content_hash' => $contentHash ?? hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $capabilityMatrix
     * @param  array<string, mixed>  $attributeMap
     * @return array<string, mixed>
     */
    private function coverageRow(
        string $id,
        array $definition,
        array $profile,
        array $capabilityMatrix,
        array $attributeMap,
        string $mode,
    ): array {
        $isAttribute = str_starts_with($id, 'attribute.');
        $path = $mode === 'connected'
            ? $definition['authorized_path']
            : $definition['public_path'];
        $present = false;
        $value = $isAttribute
            ? $this->attributeValue($attributeMap, (string) $definition['google_identifier'], $present)
            : $this->pathValue($profile, $path, $present);
        $state = $isAttribute && ! $present
            ? 'not_set'
            : $this->observedState($present, $value);
        $capabilityState = $this->capabilityState($definition, $capabilityMatrix, $state, $mode);
        $evaluation = match (true) {
            $capabilityState === 'deprecated', $capabilityState === 'retired' => $capabilityState,
            $capabilityState === 'restricted' => 'restricted',
            in_array($capabilityState, ['unsupported', 'not_implemented'], true) => 'unsupported',
            $state === 'unknown' => 'unknown',
            // Presence, absence, and an explicit false are observations, not semantic quality checks.
            in_array($state, ['observed', 'explicit_empty', 'not_set'], true) => 'quality_not_evaluated',
            default => 'unknown',
        };

        return [
            'capability_id' => $id,
            'capability_version' => $definition['capability_version'],
            'google_identifier' => $definition['google_identifier'],
            'label' => $definition['label'] ?? str($id)->replace('_', ' ')->title()->toString(),
            'section' => $definition['section'],
            'group' => $definition['group'] ?? null,
            'eligible' => true,
            'inspected' => true,
            'observed_state' => $state,
            'observed_value' => $value,
            'source' => $mode === 'connected' ? 'authorized_google' : 'public_observation',
            'observed_at' => now()->toIso8601String(),
            'capability_state' => $capabilityState,
            'read_capability' => $definition['read_capability'],
            'update_capability' => $definition['update_capability'],
            'evaluation' => $evaluation,
            'quality_evaluated' => false,
            'improvement_possible' => false,
            'requires_confirmation' => false,
            'action_supported' => false,
            'reason' => $this->coverageReason($state, $capabilityState, $definition),
            'evidence_keys' => $this->definitionEvidenceKeys($id, $definition, $profile, $state, $mode),
        ];
    }

    /**
     * Reusable capability matrix for the audited profile. Each row separates
     * applicability, public read, connected read, write support and the
     * deterministic coverage state so downstream intelligence can consume the
     * same field inventory instead of reconstructing it.
     *
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<int, array<string, mixed>>  $coverage
     * @return array<int, array<string, mixed>>
     */
    private function fieldMatrix(array $definitions, array $coverage): array
    {
        $coverageById = collect($coverage)->keyBy('capability_id');

        return collect($definitions)
            ->map(fn (array $definition, string $id): array => [
                'capability_id' => $id,
                'section' => $definition['section'] ?? null,
                'label' => $definition['label'] ?? str($id)->replace('_', ' ')->title()->toString(),
                'google_identifier' => $definition['google_identifier'] ?? null,
                'data_type' => $definition['data_type'] ?? null,
                'applicability' => [
                    'category_tokens' => $definition['category_applicability'] ?? [],
                    'eligibility' => $definition['eligibility_requirements'] ?? null,
                    'service_area' => $definition['id'] === 'service_area' ? 'conditional' : 'generic',
                ],
                'public_read' => blank($definition['public_path'] ?? null) ? 'not_available' : 'public_observed',
                'connected_read' => $this->connectedRead($definition),
                'write_support' => $this->writeSupport($definition),
                'coverage' => $coverageById->get($id) === null
                    ? null
                    : [
                        'observed_state' => $coverageById[$id]['observed_state'] ?? null,
                        'capability_state' => $coverageById[$id]['capability_state'] ?? null,
                        'evaluation' => $coverageById[$id]['evaluation'] ?? null,
                        'requires_confirmation' => $coverageById[$id]['requires_confirmation'] ?? false,
                    ],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function connectedRead(array $definition): string
    {
        if ($definition['read_capability'] === 'not_available') {
            return 'not_available';
        }

        if (str_starts_with((string) ($definition['id'] ?? ''), 'attribute.')) {
            return 'attribute_catalogue';
        }

        return blank($definition['authorized_path'] ?? null) && $definition['id'] !== 'website_evidence'
            ? 'not_implemented'
            : $definition['read_capability'];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function writeSupport(array $definition): string
    {
        if (in_array($definition['implementation_status'] ?? null, ['retired', 'deferred', 'not_implemented', 'not_verified'], true)) {
            return 'not_available';
        }

        if (in_array($definition['update_capability'] ?? null, ['supported', 'eligibility_dependent'], true)) {
            return $definition['update_capability'];
        }

        if ($definition['update_capability'] === 'customer_upload') {
            return 'customer_upload';
        }

        return 'not_available';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $profile
     * @param  array<int, array<string, mixed>>  $facts
     * @param  array<string, mixed>  $website
     * @return array<string, mixed>|null
     */
    private function deterministicOpportunity(
        array $row,
        array $profile,
        array $facts,
        array $website,
        string $mode,
    ): ?array {
        if (in_array($row['capability_state'], ['deprecated', 'retired', 'restricted'], true)) {
            return null;
        }

        if ($row['capability_id'] === 'description'
            && in_array($row['observed_state'], ['not_set', 'explicit_empty'], true)) {
            $confirmed = collect($facts)->firstWhere('key', 'business_description');
            $text = trim((string) data_get($confirmed, 'value.text', ''));

            if ($text !== '') {
                return $this->opportunity(
                    'description',
                    'Business description',
                    'needs_confirmation',
                    'No description is currently visible.',
                    $text,
                    'A factual description helps customers understand the business without guessing.',
                    ['business_fact.business_description', 'authorized_profile.primary_category'],
                    'confirm_business_description',
                    true,
                    'customer_decision',
                    'medium',
                );
            }

            if ($mode === 'connected') {
                return $this->opportunity(
                    'description',
                    'Add a business description',
                    'needs_confirmation',
                    'No description is currently visible on the Google profile.',
                    null,
                    'A clear description explains what the business offers and helps prospective customers choose with confidence.',
                    ['authorized_profile.description', 'authorized_profile.primary_category'],
                    'confirm_business_description',
                    true,
                    'search_relevance',
                    'medium',
                );
            }
        }

        if ($row['capability_id'] === 'description'
            && $row['observed_state'] === 'observed'
            && mb_strlen((string) $row['observed_value']) > 750) {
            return $this->opportunity(
                'description',
                'Business description',
                'improvement_identified',
                'The current description exceeds Google’s 750-character guidance.',
                null,
                'Shortening the description reduces policy risk and makes the core business easier to understand.',
                ['authorized_profile.description'],
                'confirm_business_description',
                true,
                'accuracy',
                'medium',
            );
        }

        if ($row['capability_id'] === 'description'
            && $row['observed_state'] === 'observed') {
            $confirmed = collect($facts)->firstWhere('key', 'business_description');
            $proposed = trim((string) data_get($confirmed, 'value.text', ''));
            $current = trim((string) $row['observed_value']);
            $quality = $this->descriptions->assessQuality($current, [
                'business_name' => data_get($profile, 'business_name'),
                'category' => data_get($profile, 'primary_category.displayName', data_get($profile, 'primary_category')),
                'services' => collect((array) data_get($profile, 'service_items', []))->map(fn (mixed $service): string => is_array($service) ? (string) ($service['name'] ?? '') : (string) $service)->filter()->values()->all(),
            ]);

            if ($proposed !== ''
                && $quality['status'] !== 'strong'
                && $this->descriptions->semanticDifference($current, $proposed)
                && $this->descriptions->validatePrepared($proposed) === []) {
                return $this->opportunity(
                    'description',
                    'Business description',
                    'improvement_identified',
                    $current,
                    $proposed,
                    'Your confirmed wording is more specific than the current description, so I prepared an accurate replacement for your approval.',
                    ['authorized_profile.description', 'business_fact.business_description'],
                    'confirm_business_description',
                    true,
                    'search_relevance',
                    'medium',
                );
            }
        }

        $periods = (array) data_get($profile, 'regular_hours.periods', data_get($profile, 'work_hours', []));

        if ($row['capability_id'] === 'regular_hours'
            && $this->looksLikeAllDayEveryDay($periods)) {
            return $this->opportunity(
                'regular_hours',
                'Regular opening hours',
                'needs_confirmation',
                'Every day is shown as open for 24 hours.',
                null,
                'I need to confirm this unusual schedule before suggesting any change.',
                ['authorized_profile.regular_hours'],
                'confirm_opening_hours',
                true,
                'customer_decision',
                'high',
            );
        }

        foreach ([
            'primary_phone' => ['confirm_primary_phone', 'The public phone number is not set.', 'business_phone'],
            'website' => ['confirm_website', 'The public website is not set.', 'website'],
        ] as $field => [$actionKey, $observed, $factKey]) {
            if ($mode !== 'connected'
                || $row['capability_id'] !== $field
                || ! in_array($row['observed_state'], ['not_set', 'explicit_empty'], true)) {
                continue;
            }

            $fact = collect($facts)->firstWhere('key', $factKey);
            $confirmed = trim((string) (
                data_get($fact, 'value.text')
                ?? data_get($fact, 'value.uri')
                ?? data_get($fact, 'value.url')
                ?? ''
            ));

            return $this->opportunity(
                $field,
                $field === 'primary_phone' ? 'Primary phone' : 'Website',
                'needs_confirmation',
                $observed,
                $confirmed !== '' ? $confirmed : null,
                'A usable contact path helps customers reach the correct business without leaving Google to search for it.',
                [
                    $field === 'primary_phone' ? 'authorized_profile.primary_phone' : 'authorized_profile.website',
                    ...($fact ? ['business_fact.'.$factKey] : []),
                ],
                $actionKey,
                true,
                'customer_decision',
                'high',
            );
        }

        if ($row['capability_id'] === 'services'
            && in_array($row['observed_state'], ['not_set', 'explicit_empty'], true)) {
            $canModifyServiceList = data_get($profile, 'metadata.canModifyServiceList');
            $fact = collect($facts)->firstWhere('key', 'services');
            $services = trim((string) data_get($fact, 'value.text', ''));

            if ($services !== '' && $canModifyServiceList !== false) {
                return $this->opportunity(
                    'service_list',
                    'Services',
                    'needs_confirmation',
                    'No structured services are currently visible.',
                    ['services' => [$services]],
                    'The service list can help customers understand the genuine core offerings.',
                    ['authorized_profile.service_items', 'business_fact.services'],
                    'confirm_services',
                    true,
                    'customer_decision',
                    'medium',
                    'Do these services accurately describe what you currently offer?',
                );
            }

            if ($mode === 'connected' && (bool) $canModifyServiceList === true) {
                return $this->opportunity(
                    'service_list',
                    'List the services you offer',
                    'needs_confirmation',
                    'No structured services are currently visible on the Google profile.',
                    null,
                    'A clear service list helps customers understand your genuine core offerings and decide whether to contact you.',
                    ['authorized_profile.service_items', 'authorized_profile.primary_category'],
                    'confirm_services',
                    true,
                    'search_relevance',
                    'medium',
                    'Which services do you currently offer?',
                );
            }
        }

        if ($row['capability_id'] === 'media') {
            $mediaCount = (int) data_get($profile, 'media_count', count((array) data_get($profile, 'media_items', [])));

            if ($row['observed_state'] === 'observed' && $mediaCount <= 1) {
                return $this->opportunity(
                    'media',
                    'Photographs',
                    'improvement_identified',
                    'The available media inventory does not show useful interior, team or product imagery.',
                    null,
                    'Authentic photos help customers recognise the business and understand what to expect. I can ask only for the most useful missing view.',
                    ['authorized_profile.media_items'],
                    'upload_business_photo',
                    true,
                    'customer_experience',
                    'low',
                );
            }

            if ($mode === 'connected' && in_array($row['observed_state'], ['not_set', 'explicit_empty'], true)) {
                return $this->opportunity(
                    'media',
                    'Add photographs',
                    'needs_confirmation',
                    'No photos are currently visible on the Google profile.',
                    null,
                    'Authentic photos help customers recognise the business and understand what to expect before they visit.',
                    ['authorized_profile.media_items'],
                    'upload_business_photo',
                    true,
                    'customer_experience',
                    'low',
                );
            }
        }

        $attributes = collect((array) data_get($profile, 'available_attributes', []));
        $accessibility = $attributes->firstWhere('parent', 'attributes/has_wheelchair_accessible_entrance');

        if ($mode === 'connected'
            && $row['capability_id'] === 'attribute.'.substr(hash('sha256', 'attributes/has_wheelchair_accessible_entrance'), 0, 16)
            && $row['observed_state'] === 'not_set'
            && is_array($accessibility)) {
            return $this->opportunity(
                'attributes',
                'Wheelchair-accessible entrance',
                'needs_confirmation',
                'This accessibility attribute is not set.',
                null,
                'I should not infer accessibility from photos or another business. One simple confirmation can resolve it.',
                ['capability_matrix.available_attributes', 'authorized_profile.current_attributes'],
                'confirm_attribute',
                true,
                'customer_experience',
                'medium',
                'Is your entrance wheelchair accessible?',
                ['attribute_id' => 'attributes/has_wheelchair_accessible_entrance'],
            );
        }

        return null;
    }

    /**
     * @param  array<int, string>  $evidenceKeys
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function opportunity(
        string $field,
        string $title,
        string $status,
        string $observed,
        mixed $proposedValue,
        string $why,
        array $evidenceKeys,
        ?string $actionKey,
        bool $requiresCustomerInput,
        string $impact,
        string $risk,
        ?string $question = null,
        array $metadata = [],
    ): array {
        return [
            'field' => $field,
            'title' => $title,
            'status' => $status,
            'current_value' => $observed,
            'proposed_value' => $proposedValue,
            'why_it_matters' => $why,
            'evidence_keys' => $evidenceKeys,
            'action_key' => $actionKey,
            'risk_level' => $risk,
            'requires_customer_input' => $requiresCustomerInput,
            'impact_category' => $impact,
            'confidence' => $evidenceKeys === [] ? 'low' : 'high',
            'uncertainty' => $proposedValue === null ? 'A factual confirmation is required.' : 'The exact proposal still requires customer approval.',
            'verification' => 'Re-read the exact field after any separately authorized change.',
            'question' => $question,
            'metadata' => $metadata,
        ];
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function serviceOpportunity(array $service): array
    {
        $name = (string) ($service['name'] ?? '');
        $status = (string) ($service['status'] ?? 'possible_confirmation');

        return $this->opportunity(
            'service_list',
            "Service: {$name}",
            $status === 'missing' ? 'improvement_identified' : 'needs_confirmation',
            'This service is not currently visible on the profile.',
            ['services' => [$name]],
            $status === 'missing'
                ? 'This service is customer-confirmed but not visible on the profile.'
                : 'This service is advertised on the website but not observed on the profile, so I need confirmation.',
            array_values((array) ($service['evidence'] ?? [])),
            'confirm_services',
            true,
            $status === 'missing' ? 'search_relevance' : 'customer_decision',
            'medium',
            $status === 'missing'
                ? "You already confirmed that you offer {$name}; I can prepare it for your profile."
                : "Do you currently offer {$name}?",
            [
                'service_id' => (string) ($service['id'] ?? ''),
                'proposed_description' => $service['proposed_description'] ?? $service['description'] ?? null,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $question
     * @return array<string, mixed>
     */
    private function attributeOpportunity(array $question): array
    {
        $display = (string) ($question['display_name'] ?? 'attribute');

        return $this->opportunity(
            'attributes',
            "Attribute: {$display}",
            'needs_confirmation',
            'This attribute is not currently set.',
            null,
            (string) ($question['reason'] ?? 'This relevant attribute is not currently set.'),
            ['capability_matrix.available_attributes', 'authorized_profile.current_attributes'],
            'confirm_attribute',
            true,
            'customer_decision',
            'medium',
            (string) ($question['reason'] ?? 'Is this attribute accurate for your business?'),
            [
                'attribute_id' => (string) ($question['attribute_id'] ?? ''),
                'value_type' => (string) ($question['value_type'] ?? 'boolean'),
                'options' => (array) ($question['options'] ?? []),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<int, array<string, mixed>>
     */
    private function keywordEvidence(array $profile): array
    {
        return collect((array) data_get($profile, 'search_keywords', []))
            ->map(fn (mixed $item): array => is_array($item)
                ? ['keyword' => (string) ($item['keyword'] ?? $item['query'] ?? ''), 'volume' => $item['monthly_searches'] ?? null]
                : ['keyword' => (string) $item])
            ->filter(fn (array $item): bool => filled($item['keyword']))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $capabilityMatrix
     */
    private function capabilityState(array $definition, array $capabilityMatrix, string $observedState, string $mode): string
    {
        if ($definition['status'] === 'deprecated') {
            return 'deprecated';
        }

        foreach ((array) ['read_capability', 'implementation_status'] as $key) {
            if (in_array($definition[$key] ?? null, ['retired', 'deferred', 'not_implemented', 'not_verified', 'public_observation_not_implemented'], true)) {
                return match ($definition[$key]) {
                    'retired' => 'retired',
                    'not_implemented', 'public_observation_not_implemented' => 'not_implemented',
                    default => 'documented_unverified',
                };
            }
        }

        $readKey = match ($definition['id']) {
            'services' => 'service_list',
            'media' => 'media',
            'reviews' => 'reviews_list',
            'description' => 'description',
            'website' => 'website',
            'primary_phone' => 'primary_phone',
            'primary_category' => 'primary_category',
            'regular_hours' => 'regular_hours',
            'special_hours' => 'special_hours',
            default => null,
        };
        $state = $readKey ? data_get($capabilityMatrix, $readKey) : null;

        if (in_array($state, ['restricted', 'not_found', 'failed', 'documented_unverified', 'not_confirmed', 'partial'], true)) {
            return $state === 'not_confirmed' ? 'unconfirmed' : $state;
        }

        if ($definition['read_capability'] === 'eligibility_dependent' && $observedState === 'unknown' && $mode === 'connected') {
            return 'documented_unverified';
        }

        return $definition['status'];
    }

    private function observedState(bool $present, mixed $value): string
    {
        if (! $present) {
            return 'unknown';
        }

        if ($value === null || $value === [] || $value === '') {
            return 'explicit_empty';
        }

        return 'observed';
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function pathValue(array $profile, ?string $path, bool &$present): mixed
    {
        if ($path === null) {
            $present = false;

            return null;
        }

        $present = Arr::has($profile, $path);

        return $present ? data_get($profile, $path) : null;
    }

    /**
     * @param  array<string, mixed>  $attributeMap
     */
    private function attributeValue(array $attributeMap, string $identifier, bool &$present): mixed
    {
        $present = array_key_exists($identifier, $attributeMap);

        return $present ? $attributeMap[$identifier] : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $attributes
     * @return array<string, mixed>
     */
    private function currentAttributeMap(array $attributes): array
    {
        $map = [];

        foreach ($attributes as $attribute) {
            $name = (string) data_get($attribute, 'name', data_get($attribute, 'attribute.name', ''));

            if ($name !== '') {
                $map[$name] = data_get($attribute, 'values', data_get($attribute, 'value', []));
            }
        }

        return $map;
    }

    private function coverageReason(string $state, string $capabilityState, array $definition): string
    {
        if ($capabilityState === 'deprecated') {
            return 'The provider marks this definition as deprecated; it cannot be proposed as a new action.';
        }

        if (in_array($capabilityState, ['retired', 'not_implemented', 'documented_unverified'], true)) {
            return 'The capability is documented or historical but is not verified as an available Greplio operation.';
        }

        return match ($state) {
            'observed' => 'A value was observed, but its semantic quality has not yet been assessed.',
            'explicit_empty' => 'The provider returned an explicit empty value; whether it needs improvement has not yet been assessed.',
            'not_set' => 'No configured value was returned for this definition; absence does not prove a missing business setting.',
            default => 'No reliable value was returned, so the field remains unknown.',
        };
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $profile
     * @return array<int, string>
     */
    private function definitionEvidenceKeys(string $id, array $definition, array $profile, string $state, string $mode): array
    {
        $keys = [];
        $path = $mode === 'public'
            ? $definition['public_path']
            : $definition['authorized_path'];

        if (filled($path)) {
            $keys[] = ($mode === 'public' ? 'public_observation.' : 'authorized_profile.').$path;
        }

        if (str_starts_with($id, 'attribute.')) {
            $name = (string) $definition['google_identifier'];
            $keys[] = 'authorized_profile.attribute.'.substr(hash('sha256', $name), 0, 16);
            $keys[] = 'capability_matrix.available_attributes';
        }

        if ($state === 'unknown' && $id === 'primary_category') {
            $keys[] = 'capability_matrix.primary_category';
        }

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * @param  array<int|string, mixed>  $periods
     */
    private function looksLikeAllDayEveryDay(array $periods): bool
    {
        if (count($periods) < 7 && ! array_is_list($periods)) {
            return false;
        }

        if (count($periods) !== 7) {
            return false;
        }

        return collect($periods)->every(function (mixed $period): bool {
            if (is_string($period)) {
                return preg_match('/(?:00:00|12:00\s*am).*(?:24:00|12:00\s*am|11:59\s*pm)/i', $period) === 1;
            }

            if (! is_array($period)) {
                return false;
            }

            $open = data_get($period, 'openTime.hours');
            $open = $open === null && ($period['openTime'] ?? null) === [] ? 0 : ($open ?? $period['openTime'] ?? null);
            $close = data_get($period, 'closeTime.hours', $period['closeTime'] ?? null);

            return ($open === 0 || $open === '00:00') && ($close === 24 || $close === '24:00' || $close === '23:59');
        });
    }
}
