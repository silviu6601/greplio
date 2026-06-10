<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Mail\Greplio\HqReportMail;
use App\Models\AlertNotificationPreference;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\User;
use App\Models\WeeklyReportDelivery;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class WeeklyReportScheduledCommandTest extends FeatureTest
{
    public function test_admin_recipient_receives_weekly_report(): void
    {
        Mail::fake();
        [$tenant, $alpha] = $this->tenantWithReportData();
        $adminEmail = $this->email('admin');
        $admin = $this->createUser($tenant, attributes: ['email' => $adminEmail]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        Mail::assertQueued(HqReportMail::class, fn (HqReportMail $mail): bool => $mail->hasTo($adminEmail)
            && $mail->report->tenant_id === $tenant->id
            && in_array($alpha->id, $mail->report->metrics['location_ids'], true));
        $this->assertSame('sent', WeeklyReportDelivery::query()->where('user_id', $admin->id)->firstOrFail()->status);
    }

    public function test_assigned_manager_receives_only_assigned_location_report_data(): void
    {
        Mail::fake();
        [$tenant, $alpha, $beta] = $this->tenantWithReportData();
        $managerEmail = $this->email('manager');
        $manager = $this->createUser($tenant, attributes: ['email' => $managerEmail]);
        $this->assignReports($manager, $alpha, true);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        Mail::assertQueued(HqReportMail::class, fn (HqReportMail $mail): bool => $mail->hasTo($managerEmail)
            && $mail->report->metrics['location_ids'] === [$alpha->id]
            && ! in_array($beta->id, $mail->report->metrics['location_ids'], true));
        $delivery = WeeklyReportDelivery::query()->where('user_id', $manager->id)->firstOrFail();
        $this->assertSame([$alpha->id], $delivery->metadata['location_ids']);
    }

    public function test_unassigned_and_receives_reports_false_users_are_skipped(): void
    {
        Mail::fake();
        [$tenant, $alpha] = $this->tenantWithReportData();
        $unassigned = $this->createUser($tenant, attributes: ['email' => $this->email('unassigned')]);
        $optedOutAssignment = $this->createUser($tenant, attributes: ['email' => $this->email('no-reports')]);
        $this->assignReports($optedOutAssignment, $alpha, false);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(0, WeeklyReportDelivery::query()->whereIn('user_id', [$unassigned->id, $optedOutAssignment->id])->count());
    }

    public function test_cross_tenant_data_never_appears_and_blocked_user_is_skipped(): void
    {
        Mail::fake();
        [$tenant, $alpha] = $this->tenantWithReportData();
        $foreignLocation = Location::factory()->create(['name' => 'Foreign Location']);
        Review::factory()->create([
            'location_id' => $foreignLocation->id,
            'rating' => 1,
            'reviewed_at' => Carbon::parse('2026-06-03 12:00:00', 'UTC'),
        ]);
        $managerEmail = $this->email('safe');
        $blockedEmail = $this->email('blocked');
        $manager = $this->createUser($tenant, attributes: ['email' => $managerEmail]);
        $blocked = $this->createUser($tenant, attributes: ['email' => $blockedEmail, 'is_blocked' => true]);
        $this->assignReports($manager, $alpha, true);
        $this->assignReports($blocked, $alpha, true);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        Mail::assertQueued(HqReportMail::class, fn (HqReportMail $mail): bool => $mail->hasTo($managerEmail)
            && ! str_contains(json_encode($mail->report->metrics), 'Foreign Location'));
        Mail::assertNotQueued(HqReportMail::class, fn (HqReportMail $mail): bool => $mail->hasTo($blockedEmail));
    }

    public function test_disabled_weekly_report_email_preference_is_skipped(): void
    {
        Mail::fake();
        [$tenant, $alpha] = $this->tenantWithReportData();
        $manager = $this->createUser($tenant, attributes: ['email' => $this->email('disabled')]);
        $this->assignReports($manager, $alpha, true);
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $manager->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioAlertType::WEEKLY_REPORT,
            'enabled' => false,
        ]);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $delivery = WeeklyReportDelivery::query()->where('user_id', $manager->id)->firstOrFail();
        $this->assertSame('skipped', $delivery->status);
        $this->assertSame('preference_disabled', $delivery->metadata['reason']);
    }

    public function test_duplicate_command_run_does_not_duplicate_successful_send(): void
    {
        Mail::fake();
        [$tenant, $alpha] = $this->tenantWithReportData();
        $manager = $this->createUser($tenant, attributes: ['email' => $this->email('duplicate-safe')]);
        $this->assignReports($manager, $alpha, true);

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)->assertSuccessful();
        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)->assertSuccessful();

        Mail::assertQueued(HqReportMail::class, 1);
        $this->assertSame(1, WeeklyReportDelivery::query()->where('user_id', $manager->id)->where('status', 'sent')->count());
    }

    public function test_failed_send_records_sanitized_failure(): void
    {
        [$tenant, $alpha] = $this->tenantWithReportData();
        $managerEmail = $this->email('secret-recipient');
        $manager = $this->createUser($tenant, attributes: ['email' => $managerEmail]);
        $this->assignReports($manager, $alpha, true);
        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new RuntimeException($managerEmail.' provider-token failed'));

        $this->artisan('greplio:send-weekly-reports --tenant='.$tenant->id)
            ->assertSuccessful();

        $delivery = WeeklyReportDelivery::query()->where('user_id', $manager->id)->firstOrFail();
        $this->assertSame('failed', $delivery->status);
        $this->assertStringNotContainsString($managerEmail, $delivery->error_message);
        $this->assertStringContainsString('[redacted]', $delivery->error_message);
    }

    private function email(string $prefix): string
    {
        return $prefix.'-'.str()->uuid().'@example.test';
    }

    private function tenantWithReportData(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $alpha = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha']);
        $beta = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Beta']);

        Review::factory()->create(['location_id' => $alpha->id, 'rating' => 5, 'reviewed_at' => Carbon::parse('2026-06-03 12:00:00', 'UTC')]);
        Review::factory()->create(['location_id' => $beta->id, 'rating' => 2, 'reviewed_at' => Carbon::parse('2026-06-04 12:00:00', 'UTC')]);

        return [$tenant, $alpha, $beta];
    }

    private function assignReports(User $user, Location $location, bool $receivesReports): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_reports' => $receivesReports,
        ]);
    }
}
