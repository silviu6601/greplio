<?php

namespace Tests\Unit;

use App\Services\Prospects\ProspectEvidenceValidator;
use Tests\TestCase;

class ProspectEvidenceValidatorTest extends TestCase
{
    public function test_clock_times_are_not_treated_as_missing_numeric_evidence(): void
    {
        $validator = app(ProspectEvidenceValidator::class);
        $registry = [
            'public_observation.work_hours' => 'Monday to Friday 10:00-19:00',
            'public_observation.services' => [],
        ];
        $output = [
            'summary' => 'Hours are visible.',
            'opportunities' => [[
                'title' => 'Keep hours accurate',
                'observed' => 'Opening hours are 10:00 to 19:00 daily.',
                'comparison' => 'The profile shows 10:00-19:00.',
                'evidence_keys' => ['public_observation.work_hours'],
            ]],
        ];

        $this->assertTrue($validator->validPriorityOutput($output, $registry));
    }

    public function test_unsupported_claims_are_rejected(): void
    {
        $validator = app(ProspectEvidenceValidator::class);
        $output = [
            'summary' => 'You are losing customers.',
            'opportunities' => [[
                'title' => 'Rank first',
                'observed' => 'You will definitely increase customers.',
                'evidence_keys' => ['public_observation.services'],
            ]],
        ];

        $this->assertFalse($validator->validPriorityOutput($output, ['public_observation.services' => []]));
        $this->assertSame('summary, count, unsafe claim or review policy check failed', $validator->lastValidationError);
    }

    public function test_structural_counts_do_not_require_dedicated_numeric_evidence(): void
    {
        $validator = app(ProspectEvidenceValidator::class);
        $registry = [
            'search_visibility.queries.0.query' => 'Heating contractor in Chicago',
            'search_visibility.queries.0.status' => 'not_observed_within_sampled_depth',
            'search_visibility.queries.0.depth' => 20,
        ];
        $output = [
            'summary' => 'Visibility is sampled.',
            'opportunities' => [[
                'title' => 'Improve discoverability',
                'observed' => 'Not observed for three generic queries (depth 20).',
                'comparison' => 'This is a limited sample (3 queries, depth 20).',
                'evidence_keys' => ['search_visibility.queries.0.query', 'search_visibility.queries.0.status', 'search_visibility.queries.0.depth'],
            ]],
        ];

        $this->assertTrue($validator->validPriorityOutput($output, $registry));
    }

    public function test_romanian_decimal_comma_and_thousands_dot_match_the_evidence_numbers(): void
    {
        $validator = app(ProspectEvidenceValidator::class);
        $registry = [
            'public_observation.rating' => 3.8,
            'public_observation.review_count' => 1073,
        ];
        $output = [
            'summary' => 'Nota publică este 3,8.',
            'opportunities' => [[
                'title' => 'Recenzii',
                'observed' => 'Nota publică este 3,8.',
                'comparison' => 'Media comparatorilor este 1.073 de recenzii.',
                'evidence_keys' => ['public_observation.rating', 'public_observation.review_count'],
            ]],
        ];

        $this->assertTrue($validator->validPriorityOutput($output, $registry));

        $output['opportunities'][0]['observed'] = 'Nota publică este 4,9.';
        $this->assertFalse($validator->validPriorityOutput($output, $registry));
    }
}
