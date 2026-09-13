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
            ->expectsOutputToContain('greplio:send-weekly-reports')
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
        $this->assertStringContainsString(
            "Description('Generate scheduled Greplio Weekly/HQ reports and deliver selected channel notices.')",
            file_get_contents(app_path('Console/Commands/SendWeeklyReportsCommand.php')),
        );
    }

    public function test_key_greplio_workflows_are_scheduled_with_overlap_protection(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString("Schedule::command('greplio:monitor-daily')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:check-dataforseo-review-tasks')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:check-dataforseo-business-profile-tasks')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:send-scheduled-review-request-campaigns')", $scheduleSource);
        $this->assertStringContainsString("Schedule::command('greplio:send-overdue-task-reminders --cooldown-hours=24')", $scheduleSource);
        $this->assertSame(1, substr_count($scheduleSource, "Schedule::command('greplio:send-overdue-task-reminders"), 'Step 24A: overdue task reminders must be scheduled exactly once.');
        $this->assertStringContainsString("Schedule::command('greplio:send-weekly-reports')", $scheduleSource);
        $this->assertStringContainsString('weeklyOn(1, \'08:00\')', $scheduleSource);
        $this->assertGreaterThanOrEqual(6, substr_count($scheduleSource, 'withoutOverlapping()'));
    }
}
