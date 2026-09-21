<?php

namespace App\Services\Greplio\LocalVisibility;

/**
 * Step 31C — versioned Local Growth playbook.
 *
 * Google Business Profile local ranking guidance is the primary authority:
 * local results are driven by relevance, distance and prominence, and the
 * exact weighting is not published. Every other consideration below is a
 * measurement/analysis pattern, never a claimed ranking truth.
 */
class LocalVisibilityGrowthPlaybook
{
    public const VERSION = 'local-growth-playbook:v1';

    /**
     * @return array<string, mixed>
     */
    public function guidance(): array
    {
        return [
            'authority' => [
                'primary' => 'Google Business Profile local ranking guidance',
                'known_signals' => ['relevance', 'distance', 'prominence'],
                'unknown' => 'The exact weighting of local ranking signals is not published.',
            ],
            'allowed_claims' => [
                'this is a supported relevance opportunity',
                'this competitor repeatedly appears in the same sampled searches',
                'the action may strengthen information relevant to that search',
                'Greplio will re-measure after the action',
                'visibility changed after the action (never "the action caused it")',
            ],
            'forbidden_claims' => [
                'any statement that an action caused or will cause a ranking change',
                'any statement that reviews are why a competitor ranks higher',
                'any promise, guarantee or timeline for ranking movement',
                'any invented service, business fact, competitor motive or algorithm detail',
            ],
            'decision_order' => [
                '1. Is there a real measured visibility problem?',
                '2. Does the business need to do anything now?',
                '3. What is the single best supported action?',
                '4. Can Greplio prepare or do it?',
                '5. When will Greplio check whether it helped?',
            ],
            'measurement_maintenance' => 'Refreshing measurements, repairing tracked searches, adding missing area measurements, waiting for more data and monitoring the next cycle are Greplio work, never customer tasks.',
            'preferred_actions' => [
                'prefer doing work for the customer over assigning them another task',
                'prefer no action over an unsupported action',
                'one customer-facing action per location, maximum',
            ],
        ];
    }

    public function hash(): string
    {
        return hash('sha256', (string) json_encode($this->guidance(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
