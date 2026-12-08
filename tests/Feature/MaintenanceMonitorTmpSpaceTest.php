<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MaintenanceMonitorTmpSpaceTest extends TestCase
{
    public function test_low_tmp_space_logs_a_warning(): void
    {
        Log::spy();
        config()->set('maintenance.tmp_dir', sys_get_temp_dir());
        config()->set('maintenance.tmp_min_free_mb', 1000000000);

        $this->artisan('maintenance:monitor-tmp-space')->assertSuccessful();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Low temporary directory space.'
                && isset($context['directory'], $context['free_bytes'], $context['threshold_bytes']));
    }

    public function test_healthy_tmp_space_reports_success(): void
    {
        Log::spy();
        config()->set('maintenance.tmp_dir', sys_get_temp_dir());
        config()->set('maintenance.tmp_min_free_mb', 1);

        $this->artisan('maintenance:monitor-tmp-space')->assertSuccessful();

        Log::shouldNotHaveReceived('warning');
    }
}
