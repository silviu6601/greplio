<?php

namespace Tests\Feature;

class GreplioScheduledCommandsTest extends FeatureTest
{
    public function test_key_greplio_commands_are_registered_with_descriptions(): void
    {
        $this->artisan('list greplio')
            ->expectsOutputToContain('greplio:monitor-daily')
            ->expectsOutputToContain('greplio:send-scheduled-review-request-campaigns')
            ->expectsOutputToContain('greplio:send-overdue-task-reminders')
            ->expectsOutputToContain('greplio:check-dataforseo-review-tasks')
            ->expectsOutputToContain('greplio:check-dataforseo-business-profile-tasks')
            ->assertSuccessful();

        $this->assertStringContainsString(
            "Description('Dispatch Greplio daily review and business profile monitoring jobs.')",
            file_get_contents(app_path('Console/Commands/GreplioDailyMonitoringCommand.php')),
        );
        $this->assertStringContainsString(
            "Description('Send due scheduled Greplio review request campaigns.')",
            file_get_contents(app_path('Console/Commands/SendScheduledReviewRequestCampaignsCommand.php')),
        );
        $this->assertStringContainsString(
            "Description('Send Greplio overdue reputation task reminders using location assignment routing.')",
            file_get_contents(app_path('Console/Commands/SendOverdueTaskRemindersCommand.php')),
        );
    }

    public function test_key_greplio_workflows_are_scheduled_with_overlap_protection(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString("Schedule::command('greplio:monitor-daily')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:check-dataforseo-review-tasks')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:check-dataforseo-business-profile-tasks')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:send-scheduled-review-request-campaigns')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:send-overdue-task-reminders')", $scheduleSource);
        $this->assertGreaterThanOrEqual(5, substr_count($scheduleSource, 'withoutOverlapping()'));
    }
}
