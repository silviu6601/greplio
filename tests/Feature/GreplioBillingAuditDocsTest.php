<?php

namespace Tests\Feature;

class GreplioBillingAuditDocsTest extends FeatureTest
{
    public function test_billing_audit_doc_exists_and_covers_current_state_and_plan(): void
    {
        $path = base_path('docs/greplio-location-based-billing-audit.md');

        $this->assertFileExists($path);

        $doc = file_get_contents($path);

        foreach ([
            'What SaaSykit billing already provides',
            'Product metadata exists',
            'Plan metadata does not currently exist',
            'subscriptions',
            'TenantSubscriptionService',
            'seat-based',
            'Greplio must not use user-seat count',
            'LocationResource',
            'LocationOnboardingService',
            'max_locations',
            'flat-rate',
            'no payment provider API calls',
            'Safest implementation plan',
        ] as $expected) {
            $this->assertStringContainsString($expected, $doc);
        }
    }
}
