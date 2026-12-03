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
        $this->assertSame('summary, count or unsafe claim check failed', $validator->lastValidationError);
    }
}
