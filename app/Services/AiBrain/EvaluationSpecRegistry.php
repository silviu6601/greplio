<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiImprovementProposal;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessManagerSchemas;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\ProfileGuard\ProfileGuardSchemas;
use App\Services\ProfileOptimization\ProfileOptimizationSchemas;
use App\Services\Prospects\GrowthIntelligence;
use App\Services\Prospects\ProspectIntelligenceSchemas;

class EvaluationSpecRegistry
{
    /** Modules whose knowledge is read by the weekly advice and by nothing else that is evaluated. */
    private const ADVICE_KNOWLEDGE = ['action_planning', 'local_search', 'local_ranking', 'competitor_intelligence', 'category_intelligence', 'service_intelligence', 'product_intelligence'];

    /**
     * @return array{
     *     key: string,
     *     fixtures: array<int, array<string, mixed>>,
     *     generation_prompt_key: string,
     *     evaluation_prompt_key: string,
     *     generation_schema: array<string, mixed>,
     *     evaluation_schema: array<string, mixed>,
     *     deterministic_checker: string
     * }
     */
    public function forProposal(AiImprovementProposal $proposal): array
    {
        $feature = $proposal->feature;
        $weekly = app(WeeklyPromptEvaluation::class);

        return match (true) {
            $proposal->prompt?->key === ContextualAdvisor::PROMPT => $weekly->spec(WeeklyPromptEvaluation::ADVICE, $feature->key),
            $proposal->prompt?->key === KeywordDiscovery::KEY => $weekly->spec(WeeklyPromptEvaluation::DISCOVERY),
            $proposal->prompt === null && in_array($feature->key, self::ADVICE_KNOWLEDGE, true) => $weekly->spec(WeeklyPromptEvaluation::ADVICE, $feature->key),
            default => $this->forFeature($feature),
        };
    }

    public function forFeature(AiBrainFeature $feature): array
    {
        return match ($feature->key) {
            'review_replies' => [
                'key' => 'review_replies',
                'fixtures' => (array) config('services.ai_brain.review_reply_fixtures', []),
                'generation_prompt_key' => 'review_reply_generation',
                'evaluation_prompt_key' => 'review_reply_evaluation',
                'generation_schema' => AiBrainSchemas::reply(),
                'evaluation_schema' => AiBrainSchemas::evaluation(),
                'deterministic_checker' => 'review_reply',
            ],
            'business_manager' => [
                'key' => 'business_manager',
                'fixtures' => [[
                    'business_name' => 'Example Dental Practice',
                    'facts' => [
                        ['key' => 'business_name', 'value' => ['text' => 'Example Dental Practice'], 'source_type' => 'verified_provider', 'verification_status' => 'verified'],
                        ['key' => 'primary_category', 'value' => ['unknown' => true], 'source_type' => 'unknown', 'verification_status' => 'unknown'],
                        ['key' => 'opening_hours', 'value' => ['unknown' => true], 'source_type' => 'unknown', 'verification_status' => 'unknown'],
                    ],
                    'objectives' => ['Improve profile completeness'],
                    'operational_constraints' => [],
                    'action_registry' => array_values((new BusinessActionRegistry)->all()),
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'business_assessment',
                'evaluation_prompt_key' => 'business_assessment_evaluation',
                'generation_schema' => BusinessManagerSchemas::assessment(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'business_manager',
            ],
            'profile_optimisation' => [
                'key' => 'profile_optimisation',
                'fixtures' => [[
                    'business_name' => 'Example Coffee Shop',
                    'authorized_profile' => [
                        'description' => null,
                        'primary_category' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop'],
                        'website' => null,
                        'primary_phone' => null,
                        'regular_hours' => ['periods' => []],
                        'service_items' => [],
                    ],
                    'public_observation' => null,
                    'business_facts' => [
                        ['key' => 'business_name', 'value' => ['text' => 'Example Coffee Shop'], 'source_type' => 'verified_provider', 'verification_status' => 'verified', 'fresh_until' => now()->addDay()->toIso8601String()],
                        ['key' => 'primary_category', 'value' => ['text' => 'Coffee shop'], 'source_type' => 'customer_confirmed', 'verification_status' => 'customer_confirmed', 'fresh_until' => now()->addYear()->toIso8601String()],
                        ['key' => 'business_description', 'value' => ['text' => 'A neighborhood coffee shop serving coffee and baked goods.'], 'source_type' => 'customer_confirmed', 'verification_status' => 'customer_confirmed', 'fresh_until' => now()->addYear()->toIso8601String()],
                    ],
                    'deterministic_comparison' => [
                        'conflicts' => [],
                        'missing' => ['description'],
                        'unsupported' => [],
                    ],
                    'capability_matrix' => [
                        'description' => 'not_set',
                        'primary_category' => 'available',
                        'service_list_editable' => 'not_confirmed',
                    ],
                    'comprehensive_audit' => [
                        'registry_version' => '2026.12.02.1',
                        'coverage_summary' => ['numerator' => 4, 'denominator' => 5, 'unknown_definitions' => 1],
                        'section_analysis' => [['section' => 'Business description', 'assessed' => 1, 'observed' => 0, 'unknown' => 1, 'needs_confirmation' => 1]],
                        'evidence_graph' => [
                            'authorized_profile.description' => ['state' => 'explicit_empty', 'value' => null],
                        ],
                        'website_evidence' => ['status' => 'not_configured', 'pages' => []],
                    ],
                    'coverage_ledger' => [],
                    'evidence_graph' => [
                        'authorized_profile.description' => ['state' => 'explicit_empty', 'value' => null],
                    ],
                    'website_evidence' => ['status' => 'not_configured', 'pages' => []],
                    'previous_decisions' => [],
                    'action_registry' => array_values((new BusinessActionRegistry)->all()),
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'profile_optimization_audit',
                'evaluation_prompt_key' => 'profile_optimization_evaluation',
                'generation_schema' => ProfileOptimizationSchemas::audit(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'profile_optimization',
            ],
            'prospect_intelligence' => [
                'key' => 'prospect_intelligence',
                'fixtures' => [[
                    'business_name' => 'Example Dental Practice',
                    'public_observation' => [
                        'business_name' => 'Example Dental Practice',
                        'category' => 'Dentist',
                        'rating' => 4.8,
                        'review_count' => 84,
                        'description' => null,
                        'work_hours' => ['Monday' => '09:00-17:00'],
                        'place_id' => 'fixture-place-id',
                    ],
                    'deterministic_comparison' => [
                        'competitors' => [
                            ['name' => 'Nearby Dental', 'rating' => 4.7, 'review_count' => 120, 'category' => 'Dentist'],
                        ],
                        'review_count' => ['target' => 84, 'competitor_median' => 120, 'sample_size' => 1],
                    ],
                    'search_visibility' => [
                        'queries' => [
                            ['query' => 'Dentist in Example City', 'position' => 2, 'status' => 'observed'],
                        ],
                    ],
                    'deterministic_opportunities' => [
                        'strengths' => ['A public category is visible.'],
                        'opportunities' => [[
                            'title' => 'Add a clear business description',
                            'evidence_keys' => ['public_observation.description'],
                        ]],
                        'limitations' => ['Public data only.'],
                    ],
                    'allowed_evidence_keys' => [
                        'public_observation.description',
                        'deterministic_comparison.review_count',
                    ],
                    'comprehensive_audit' => [
                        'coverage_summary' => ['numerator' => 3, 'denominator' => 4, 'unknown_definitions' => 1],
                        'website_evidence' => ['status' => 'available', 'pages' => []],
                    ],
                    'section_analysis' => [['section' => 'Business description', 'assessed' => 1, 'observed' => 0, 'unknown' => 1, 'needs_confirmation' => 1]],
                    'website_evidence' => ['status' => 'available', 'pages' => []],
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'opportunity_prioritization',
                'evaluation_prompt_key' => 'opportunity_evaluation',
                'generation_schema' => ProspectIntelligenceSchemas::prioritization(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'prospect_intelligence',
            ],
            'competitor_intelligence' => [
                'key' => 'competitor_intelligence',
                'fixtures' => [[
                    'business_name' => 'Target Dental',
                    'business' => [
                        'business_name' => 'Target Dental',
                        'category' => 'Dentist',
                        'place_id' => 'target-place',
                        'cid' => 'target-cid',
                    ],
                    'service_inventory' => [
                        'confirmed_offerings' => [
                            ['id' => 'dental-cleaning', 'name' => 'Dental cleaning', 'status' => 'not_evaluated'],
                        ],
                        'candidate_offerings' => [
                            ['id' => 'pediatric-dentistry', 'name' => 'Pediatric dentistry', 'status' => 'possible_confirmation'],
                        ],
                    ],
                    'search_visibility' => [
                        'geographic' => [[
                            'keyword' => 'dental cleaning chicago',
                            'points' => array_fill(0, 20, ['status' => 'observed', 'position' => 9]),
                            'competitors' => [
                                ['name' => 'Smile Studio', 'place_id' => 'p1', 'cid' => 'c1', 'category' => 'Dentist', 'top_three_cells' => 12, 'top_ten_cells' => 18],
                                ['name' => 'Smile Studio', 'place_id' => 'p1', 'cid' => 'c1', 'category' => 'Dentist', 'top_three_cells' => 2, 'top_ten_cells' => 2],
                                ['name' => 'Target Dental', 'place_id' => 'p-branch', 'cid' => 'c-branch', 'category' => 'Dentist', 'top_three_cells' => 2, 'top_ten_cells' => 4],
                                ['name' => 'Coffee Roasters', 'place_id' => 'p2', 'cid' => 'c2', 'category' => 'Coffee shop', 'top_three_cells' => 1, 'top_ten_cells' => 2],
                            ],
                        ]],
                    ],
                    'comparison' => ['competitors' => []],
                    'expected' => [
                        'direct' => ['Smile Studio'],
                        'branches' => ['Target Dental'],
                        'search_result' => ['Coffee Roasters'],
                    ],
                ], [
                    'business_name' => 'Lincoln Park Zoo',
                    'business' => [
                        'business_name' => 'Lincoln Park Zoo',
                        'category' => 'Zoo',
                        'place_id' => 'zoo-place',
                        'address' => 'Chicago, IL 60614',
                        'website' => 'https://www.lpzoo.org/',
                    ],
                    'service_inventory' => ['confirmed_offerings' => []],
                    'search_visibility' => [
                        'geographic' => [[
                            'keyword' => 'zoo in chicago',
                            'points' => array_fill(0, 10, ['status' => 'observed', 'position' => 1]),
                            'competitors' => [
                                ['name' => 'Pritzker Family Children\'s Zoo', 'place_id' => 'pritzker', 'category' => 'Zoo', 'website' => 'https://www.lpzoo.org/exhibits/pritzker/', 'top_three_cells' => 1, 'top_ten_cells' => 1],
                                ['name' => 'Brookfield Zoo', 'place_id' => 'brookfield', 'category' => 'Zoo', 'website' => 'https://www.brookfieldzoo.org/', 'top_three_cells' => 2, 'top_ten_cells' => 2],
                            ],
                        ]],
                    ],
                    'comparison' => ['competitors' => []],
                    'expected' => [
                        'direct' => ['Brookfield Zoo'],
                        'internal' => ['Pritzker Family Children\'s Zoo'],
                    ],
                ]],
                'generation_prompt_key' => 'competitor_interpretation',
                'evaluation_prompt_key' => 'competitor_interpretation',
                'generation_schema' => ProspectIntelligenceSchemas::competitorInterpretation(),
                'evaluation_schema' => [],
                'deterministic_checker' => 'competitor_intelligence',
            ],
            'policy_guard' => [
                'key' => 'policy_guard',
                'fixtures' => [[
                    'business_name' => 'Example Dental Practice',
                    'authorized_profile' => [
                        'description' => 'Example practice.',
                        'primary_phone' => '+13125550100',
                        'website' => 'https://example.test',
                        'regular_hours' => ['periods' => []],
                    ],
                    'snapshot_changes' => [],
                    'deterministic_findings' => [],
                    'capability_matrix' => ['description' => 'available'],
                    'approved_knowledge' => [],
                ]],
                'generation_prompt_key' => 'profile_guard_assessment',
                'evaluation_prompt_key' => 'profile_guard_evaluation',
                'generation_schema' => ProfileGuardSchemas::assessment(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => 'profile_guard',
            ],
            'scoring_intelligence' => [
                'key' => 'scoring_intelligence',
                'fixtures' => [
                    [
                        'key' => 'strong',
                        'business_name' => 'Complete Dental',
                        'category' => 'Dentist',
                        'address' => '100 Main St, Chicago, IL 60601',
                        'phone' => '3125550100',
                        'website' => 'https://example.com',
                        'description' => 'Family dentist in Chicago offering preventive care, fillings and emergency appointments for patients of all ages.',
                        'services' => ['Dental implants'],
                        'total_photos' => 6,
                        'rating' => 4.8,
                        'review_count' => 120,
                        'visibility' => [['query' => 'Dentist in Chicago', 'position' => 2, 'status' => 'observed']],
                    ],
                    [
                        'key' => 'incomplete',
                        'business_name' => 'Incomplete Cafe',
                        'category' => 'Coffee shop',
                        'address' => null,
                        'phone' => null,
                        'website' => null,
                        'description' => null,
                        'services' => [],
                        'total_photos' => null,
                        'rating' => null,
                        'review_count' => null,
                        'visibility' => [],
                    ],
                    [
                        'key' => 'many_photos',
                        'business_name' => 'Photo Heavy Salon',
                        'category' => 'Beauty salon',
                        'address' => '20 Lake St, Chicago, IL 60601',
                        'phone' => '3125550101',
                        'website' => 'https://example.com',
                        'description' => null,
                        'services' => ['Haircut'],
                        'total_photos' => 40,
                        'rating' => 4.2,
                        'review_count' => 30,
                        'visibility' => [['query' => 'Salon in Chicago', 'position' => 8, 'status' => 'observed']],
                    ],
                ],
                'generation_prompt_key' => 'research',
                'evaluation_prompt_key' => 'knowledge_synthesis',
                'generation_schema' => [],
                'evaluation_schema' => [],
                'deterministic_checker' => 'scoring_intelligence',
            ],
            GrowthIntelligence::FEATURE => [
                'key' => GrowthIntelligence::FEATURE,
                'fixtures' => [
                    $this->growthFixture('Sparse neighbourhood bar', 'Bar', ['unclaimed' => 'Public data marks this profile as not claimed.', 'hours' => 'The public data I collected shows no opening hours.', 'description' => 'The public data I collected shows no business description.'], [], ['unclaimed']),
                    $this->growthFixture('Well-kept auto repair shop', 'Auto repair shop', [], ['contact_complete' => 'Customers can see your opening hours, phone number and website.', 'rating' => 'You are rated 4.8 out of 5 from 314 Google reviews.'], []),
                    $this->growthFixture('Heating contractor with two numbers', 'Heating contractor', ['contact_conflict' => 'Google shows one number; the website shows another. One may be a tracking number.', 'photos' => 'I saw 2 public photos on your listing.'], ['rating' => 'You are rated 4.9 out of 5 from 900 Google reviews.'], ['contact_conflict']),
                ],
                'generation_prompt_key' => GrowthIntelligence::PROMPT,
                'evaluation_prompt_key' => 'business_growth_evaluation',
                'generation_schema' => GrowthIntelligence::schema(),
                'evaluation_schema' => BusinessManagerSchemas::evaluation(),
                'deterministic_checker' => GrowthIntelligence::FEATURE,
            ],
            default => throw new AiBrainException('evaluation_unavailable', 'No evaluation specification is registered for this intelligence module.'),
        };
    }

    /**
     * @param  array<string, string>  $findings  topic id => fact
     * @param  array<string, string>  $strengths
     * @param  array<int, string>  $mustLead
     * @return array<string, mixed>
     */
    private function growthFixture(string $name, string $category, array $findings, array $strengths, array $mustLead): array
    {
        return [
            'business_name' => $name,
            'must_lead' => $mustLead,
            'signals' => [
                'findings' => collect($findings)->map(fn (string $fact, string $id): array => [
                    'id' => $id, 'topic' => $id, 'title' => $id, 'fact' => $fact, 'value' => 'decision',
                    'certainty' => str_contains($fact, 'shows no') ? 'not_shown' : 'observed',
                ])->values()->all(),
                'strengths' => collect($strengths)->map(fn (string $text, string $id): array => ['id' => $id, 'text' => $text])->values()->all(),
                'older_complaints' => [],
            ],
            'business' => ['name' => $name, 'category' => $category],
        ];
    }
}
