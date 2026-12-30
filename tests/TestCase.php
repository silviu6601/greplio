<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every provider call in a test is faked, so task behaviour is exercised as if the processor were
        // eligible. The shipped setting is false and AiRoutingPolicyTest covers the blocked behaviour.
        config(['services.ai_brain.providers.deepseek.private_data' => true]);
    }
}
