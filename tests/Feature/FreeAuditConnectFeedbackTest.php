<?php

namespace Tests\Feature;

class FreeAuditConnectFeedbackTest extends FeatureTest
{
    public function test_free_audit_connect_error_is_visible_on_the_entry_page(): void
    {
        $this->withSession(['free_audit_error' => 'You are trying to connect too often. Please wait a minute and try again.'])
            ->get(route('prospect-analysis.index'))
            ->assertSuccessful()
            ->assertSee('You are trying to connect too often. Please wait a minute and try again.');
    }
}
