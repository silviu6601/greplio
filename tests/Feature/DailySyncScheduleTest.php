<?php

namespace Tests\Feature;

class DailySyncScheduleTest extends FeatureTest
{
    public function test_daily_sync_schedule_uses_configurable_monitoring_command(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));
        $servicesSource = file_get_contents(config_path('services.php'));

        $this->assertStringContainsString("Schedule::command('greplio:monitor-daily')", $scheduleSource);
        $this->assertStringContainsString('daily_review_sync_enabled', $scheduleSource);
        $this->assertStringContainsString('daily_business_profile_sync_enabled', $scheduleSource);
        $this->assertStringContainsString('daily_sync_time', $scheduleSource);
        $this->assertStringContainsString('withoutOverlapping()', $scheduleSource);

        $this->assertStringContainsString('GREPLIO_DAILY_REVIEW_SYNC_ENABLED', $servicesSource);
        $this->assertStringContainsString('GREPLIO_DAILY_BUSINESS_PROFILE_SYNC_ENABLED', $servicesSource);
        $this->assertStringContainsString('GREPLIO_DAILY_SYNC_TIME', $servicesSource);
    }

    public function test_daily_sync_environment_keys_are_documented(): void
    {
        $envExample = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('GREPLIO_DAILY_REVIEW_SYNC_ENABLED=true', $envExample);
        $this->assertStringContainsString('GREPLIO_DAILY_BUSINESS_PROFILE_SYNC_ENABLED=true', $envExample);
        $this->assertStringContainsString('GREPLIO_DAILY_SYNC_TIME=02:00', $envExample);
    }
}
