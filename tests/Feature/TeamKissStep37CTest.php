<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\InvitationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\StaffTasks;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\AdvancedNotificationRules;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\Invitations\Pages\ListInvitations;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages\ListStaffWorkingSchedules;
use App\Filament\Dashboard\Widgets\NotificationCategoryMatrixWidget;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use App\Services\Greplio\Tasks\StaffWorkloadBuilder;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Step 37C — workload rollup, working-hours truth and notification cleanup.
 */
class TeamKissStep37CTest extends FeatureTest
{
    public function test_same_source_assignments_roll_into_one_workload_row(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        foreach (range(1, 8) as $index) {
            $draft = $this->draft($tenant, $this->review($tenant, $location));
            $this->draftTask($tenant, $location, $draft);
        }

        $rows = app(StaffWorkloadBuilder::class)->rows($tenant);

        $this->assertCount(1, $rows);
        $this->assertSame('Review replies', $rows[0]['work']);
        $this->assertSame(8, $rows[0]['item_count']);
        $this->assertSame('Rooftop Bars', $rows[0]['location'] === 'Rooftop Bars' ? 'Rooftop Bars' : $rows[0]['location']);
    }

    public function test_workloads_never_merge_locations_or_assignees(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $other = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second Site']);
        $member = $this->createUser($tenant, attributes: ['email' => 'workload-member-'.$tenant->id.'@example.test']);

        $this->profileTask($tenant, $location, 'missing_website');
        $this->profileTask($tenant, $other, 'missing_website');
        $this->profileTask($tenant, $location, 'missing_phone', ['assigned_to_user_id' => $member->id]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'website' => null,
            'phone' => null,
            'total_photos' => 1,
            'synced_at' => now(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $other->id,
            'website' => null,
            'phone' => null,
            'total_photos' => 1,
            'synced_at' => now(),
        ]);

        $rows = app(StaffWorkloadBuilder::class)->rows($tenant);

        $this->assertCount(3, $rows);
        $assignees = array_map(fn (array $row): string => $row['assigned_to'], $rows);
        sort($assignees);

        $expectedAssignees = [$member->name, 'Unassigned', 'Unassigned'];
        sort($expectedAssignees);

        $this->assertSame(
            $expectedAssignees,
            $assignees,
        );
    }

    public function test_duplicate_rows_do_not_inflate_the_item_count(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        /* The historical generator wrote four conditions with the same type. */
        $this->profileTask($tenant, $location, 'missing_website');
        $this->profileTask($tenant, $location, 'missing_phone');
        $this->profileTask($tenant, $location, 'missing_hours');
        $this->profileTask($tenant, $location, 'low_photo_count');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'website' => null,
            'phone' => null,
            'work_hours' => null,
            'total_photos' => 0,
            'synced_at' => now(),
        ]);

        $rows = app(StaffWorkloadBuilder::class)->rows($tenant);

        $this->assertCount(1, $rows);
        $this->assertSame(4, $rows[0]['item_count']);
    }

    public function test_stale_and_orphan_tasks_never_reach_the_workload(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        [$foreignTenant, , $foreignLocation] = $this->fixture();

        /* Source resolved: profile already has a website. */
        $stale = $this->profileTask($tenant, $location, 'missing_website');
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'website' => 'https://example.test/',
            'phone' => '+40700000000',
            'work_hours' => ['timetable' => []],
            'total_photos' => 12,
            'synced_at' => now(),
        ]);

        /* Foreign source reference: draft lives in another tenant. */
        $foreignReview = $this->review($foreignTenant, $foreignLocation);
        $foreignDraft = $this->draft($foreignTenant, $foreignReview);
        $orphan = $this->draftTask($tenant, $location, $foreignDraft);

        $rows = app(StaffWorkloadBuilder::class)->rows($tenant);

        $this->assertSame([], $rows);
        $this->assertFalse(app(ReputationTaskCanonicalSource::class)->isActionable($stale));
        $this->assertFalse(app(ReputationTaskCanonicalSource::class)->isActionable($orphan));
        $this->assertNull(app(ReputationTaskCanonicalSource::class)->canonicalUrl($orphan));

        /* Foreign data is untouched. */
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $foreignDraft->refresh()->status);
    }

    public function test_workload_page_renders_rollup_rows_and_hides_raw_actions(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $review = $this->review($tenant, $location);
        $this->draftTask($tenant, $location, $this->draft($tenant, $review));
        $this->act($tenant, $admin);

        Livewire::test(StaffTasks::class)
            ->assertOk()
            ->assertSee('Work')
            ->assertSee('Items')
            ->assertSee('Assigned to')
            ->assertSee('Due')
            ->assertSee('Priority')
            ->assertSee('Status')
            ->assertSee('Review replies')
            ->assertDontSee('Escalation')
            ->assertDontSee('Last Reminded')
            ->assertDontSee('reply_to_reviews')
            ->assertDontSee('review_reply_draft');
    }

    public function test_working_hours_validation_rejects_incomplete_or_empty_windows(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $member = $this->createUser($tenant, attributes: ['email' => 'shift2@example.test']);

        $this->expectException(\InvalidArgumentException::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '09:00:00',
            'enabled' => true,
        ]);
    }

    public function test_working_hours_missing_times_are_rejected(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $member = $this->createUser($tenant, attributes: ['email' => 'shift3@example.test']);

        $this->expectException(\InvalidArgumentException::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'tuesday_enabled' => true,
            'enabled' => true,
        ]);
    }

    public function test_incomplete_legacy_schedule_is_shown_as_incomplete_and_never_filters_notifications(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $member = $this->createUser($tenant, attributes: ['email' => 'legacy-shift@example.test']);

        /* Legacy row created before validation existed. */
        $schedule = new StaffWorkingSchedule([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'timezone' => 'Africa/Abidjan',
            'monday_enabled' => true,
            'monday_start_time' => '14:06:23',
            'monday_end_time' => '14:06:25',
            'tuesday_enabled' => true,
            'enabled' => true,
        ]);
        $schedule->saveQuietly();

        $this->assertTrue($schedule->hasIncompleteDays());
        $this->assertTrue($schedule->isWithinWorkingHours('2026-09-23 09:00:00'));
        $this->assertFalse($schedule->isUsableAsFilter());
        $this->assertSame('Mon not set · Tue not set', $schedule->workingHoursSummary());
        $this->assertSame(['Monday', 'Tuesday'], $schedule->invalidDayNamesLabel());

        $this->act($tenant, $admin);

        Livewire::test(ListStaffWorkingSchedules::class)
            ->assertOk()
            ->assertSee('Incomplete schedule')
            ->assertSee('Set hours for Monday, Tuesday.')
            ->assertSee('Fix schedule')
            ->assertSee('Hours');
    }

    public function test_valid_schedule_renders_compact_readable_hours(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $member = $this->createUser($tenant, attributes: ['email' => 'valid-shift@example.test']);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '10:00:00',
            'wednesday_end_time' => '18:00:00',
            'enabled' => true,
        ]);

        $this->assertFalse($schedule->hasIncompleteDays());
        $this->assertTrue($schedule->isUsableAsFilter());
        $this->assertSame('Mon 09:00–17:00 · Wed 10:00–18:00', $schedule->workingHoursSummary());
        $this->assertSame('Monday, Wednesday', implode(', ', $schedule->enabledDayNamesLabel()));
    }

    public function test_notification_categories_are_identical_across_surfaces(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->act($tenant, $admin);

        $expected = array_map(
            fn (string $category): string => CustomerNotificationCategory::label($category),
            CustomerNotificationCategory::CATEGORIES,
        );

        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->assertSee($expected[0])
            ->assertSee($expected[1])
            ->assertSee($expected[2])
            ->assertSee($expected[3])
            ->assertSee($expected[4]);

        $mobile = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]));
        $payload = $mobile->json();
        $labels = array_map(fn (array $row): string => $row['label'], $payload['categories'] ?? []);

        $this->assertSame($expected, $labels, 'Mobile must use the same five customer categories, in order.');
        $this->assertSame(count($expected), count(array_unique($labels)));
        $this->assertContains(CustomerNotificationCategory::label(CustomerNotificationCategory::GOOGLE_PROFILE), $labels);
    }

    public function test_mobile_category_toggle_writes_one_canonical_row(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->act($tenant, $admin);

        app(AlertNotificationPreferenceService::class)->setCategoryChannel(
            $tenant,
            $admin,
            AlertNotificationChannel::NTFY,
            CustomerNotificationCategory::GOOGLE_PROFILE,
            true,
        );

        $this->assertDatabaseHas(AlertNotificationPreference::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'channel' => AlertNotificationChannel::NTFY,
            'alert_type' => CustomerNotificationCategory::GOOGLE_PROFILE,
            'enabled' => true,
        ]);

        $this->assertTrue(app(AlertNotificationPreferenceService::class)->categoryChannelEnabled(
            $tenant,
            $admin,
            AlertNotificationChannel::NTFY,
            CustomerNotificationCategory::GOOGLE_PROFILE,
        ));
    }

    public function test_advanced_rules_are_secondary_and_customer_safe(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->act($tenant, $admin);

        $this->assertFalse(AdvancedNotificationRules::shouldRegisterNavigation());

        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertOk()
            ->assertDontSee('Metadata')
            ->assertSee('Advanced notification rules');

        Livewire::test(AdvancedNotificationRules::class)
            ->assertOk()
            ->assertSee('Advanced notification rules')
            ->assertSee('Notification')
            ->assertDontSee('metadata');
    }

    public function test_invitation_actions_follow_the_lifecycle(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $pending = $this->invitation($tenant, $admin, ['email' => 'pending@example.test']);
        $expired = $this->invitation($tenant, $admin, ['email' => 'expired@example.test', 'expires_at' => now()->subDay()]);
        $accepted = $this->invitation($tenant, $admin, [
            'email' => 'accepted@example.test',
            'status' => InvitationStatus::ACCEPTED->value,
            'accepted_at' => now()->subDay(),
        ]);

        $this->act($tenant, $admin);

        Livewire::test(ListInvitations::class)
            ->assertTableActionVisible('resendInvitation', $pending)
            ->assertTableActionVisible('copyInvitationLink', $pending)
            ->assertTableActionVisible('delete', $pending)
            ->assertTableActionHidden('delete', $expired)
            ->assertTableActionVisible('inviteAgain', $expired)
            ->assertTableActionHidden('delete', $accepted)
            ->assertTableActionHidden('resendInvitation', $accepted)
            ->assertTableActionVisible('viewMember', $accepted);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);

        return [$tenant, $admin, $location];
    }

    private function review(Tenant $tenant, Location $location): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
    }

    private function draft(Tenant $tenant, Review $review): ReviewReplyDraft
    {
        return ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function draftTask(Tenant $tenant, Location $location, ReviewReplyDraft $draft, array $attributes = []): ReputationTask
    {
        return ReputationTask::query()->create($attributes + [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Review reply draft',
            'source' => 'review_reply_draft',
            'source_key' => 'review-reply-draft:'.$draft->id,
            'metadata' => ['priority' => 'normal'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function profileTask(Tenant $tenant, Location $location, string $condition, array $attributes = []): ReputationTask
    {
        return ReputationTask::query()->create($attributes + [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Profile work',
            'source' => 'business_profile_snapshot',
            'source_key' => 'recommended:business_profile:'.$condition,
            'metadata' => ['priority' => 'normal', 'condition' => $condition],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invitation(Tenant $tenant, User $inviter, array $attributes = []): Invitation
    {
        return Invitation::query()->create($attributes + [
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
