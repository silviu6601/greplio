<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\EditAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\ReputationTasks\Pages\ListReputationTasks;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages\ListStaffWorkingSchedules;
use App\Filament\Dashboard\Widgets\NotificationCategoryMatrixWidget;
use App\Filament\Dashboard\Widgets\NotificationChannelsWidget;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Step 37B — Team KISS completion: Staff Tasks as an action queue, truthful
 * Working Hours, and customer-level notification categories.
 */
class TeamKissStep37BTest extends FeatureTest
{
    public function test_staff_tasks_default_table_is_a_simple_action_queue(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->task($tenant, $location, ['title' => 'Add website to Google profile']);
        $this->act($tenant, $admin);

        Livewire::test(ListReputationTasks::class)
            ->assertOk()
            ->assertSee('Task')
            ->assertSee('Location')
            ->assertSee('Assigned to')
            ->assertSee('Due')
            ->assertSee('Priority')
            ->assertSee('Status')
            /* Technical lifecycle columns are no longer part of the customer screen. */
            ->assertDontSee('Escalation')
            ->assertDontSee('Last Reminded')
            ->assertDontSee('Reopened At')
            ->assertDontSee('Reply To Reviews');
    }

    public function test_staff_tasks_tabs_separate_live_work_from_stale_and_completed(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $live = $this->task($tenant, $location, ['title' => 'Live profile work']);
        $completed = $this->task($tenant, $location, [
            'title' => 'Already done',
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now()->subDay(),
        ]);
        $stale = $this->profileTask($tenant, $location, 'missing_website', ['title' => 'Stale profile work']);

        /* The profile now has a website, so the recommendation is no longer true. */
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'website' => 'https://example.test/',
            'phone' => '+40700000000',
            'work_hours' => ['timetable' => []],
            'total_photos' => 12,
            'synced_at' => now(),
        ]);

        $this->act($tenant, $admin);

        Livewire::test(ListReputationTasks::class)
            ->assertCanSeeTableRecords([$live])
            ->assertCanNotSeeTableRecords([$completed, $stale])
            ->set('activeTab', 'completed')
            ->assertCanSeeTableRecords([$completed])
            ->assertCanNotSeeTableRecords([$live])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$live, $completed, $stale]);
    }

    public function test_staff_task_points_at_its_canonical_manager_and_never_owns_the_truth(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'draft_text' => 'Thank you for the feedback.',
            'requires_approval' => true,
        ]);

        $task = $this->task($tenant, $location, [
            'title' => 'Review reply draft',
            'source' => 'review_reply_draft',
            'source_key' => 'review-reply-draft:'.$draft->id,
        ]);

        $source = app(ReputationTaskCanonicalSource::class)->resolve($task->fresh());

        $this->assertSame('Reviews', $source['label']);
        $this->assertSame(ReputationTaskCanonicalSource::STATE_OPEN, $source['state']);

        /* Marking the assignment done must not silently resolve the canonical item. */
        app(ReputationTaskService::class)->markComplete($tenant, $task, null, $admin, 'Replied on the phone');

        $this->assertSame(ReputationTaskStatus::COMPLETED, $task->refresh()->status);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->refresh()->status);
        $this->assertNull($draft->published_at ?? null);
    }

    public function test_settled_canonical_items_close_their_staff_tasks(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'draft_text' => 'Thanks!',
        ]);

        $task = $this->task($tenant, $location, [
            'source' => 'review_reply_draft',
            'source_key' => 'review-reply-draft:'.$draft->id,
        ]);

        $closed = app(ReputationTaskService::class)->closeTasksForSettledSource(
            $tenant,
            'review_reply_draft',
            'review-reply-draft:'.$draft->id,
            'The reply was published to Google.',
        );

        $this->assertSame(1, $closed);
        $this->assertSame(ReputationTaskStatus::COMPLETED, $task->refresh()->status);
        /* Closing the assignment does not change the canonical draft. */
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->refresh()->status);

        /* A resolved customer issue closes its task as well. */
        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        $riskTask = $this->task($tenant, $location, [
            'source' => 'review_risk_alert',
            'source_key' => 'review-risk-alert:'.$alert->id.':v1',
        ]);

        app(ReputationTaskService::class)->closeTasksForSettledSource(
            $tenant,
            'review_risk_alert',
            'review-risk-alert:'.$alert->id,
            'This customer issue was resolved.',
            true,
        );

        $this->assertSame(ReputationTaskStatus::COMPLETED, $riskTask->refresh()->status);
        $this->assertSame(ReviewRiskAlertStatus::OPEN, $alert->refresh()->status);
    }

    public function test_working_hours_copy_is_truthful_and_hours_are_readable(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $member = $this->createUser($tenant, attributes: ['email' => 'shift@example.test']);
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'timezone' => 'Europe/Bucharest',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '09:00:00',
            'wednesday_end_time' => '17:00:00',
            'enabled' => true,
        ]);

        $this->act($tenant, $admin);

        Livewire::test(ListStaffWorkingSchedules::class)
            ->assertOk()
            ->assertSee('Set when each team member normally works')
            ->assertDontSee('not yet delayed')
            ->assertDontSee('future notification timing')
            ->assertSee('Monday, Wednesday')
            ->assertSee('Mon 09:00–17:00')
            ->assertSee('Wed 09:00–17:00');
    }

    public function test_notification_page_leads_with_customer_categories(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->act($tenant, $admin);

        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertOk()
            ->assertSee('Notifications')
            ->assertDontSee('Metadata')
            ->assertDontSee('Optional destination override');

        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->assertOk()
            ->assertSee('Needs my approval')
            ->assertSee('Customer problems')
            ->assertSee('Google profile')
            ->assertSee('Operations')
            ->assertSee('Reports')
            ->assertSee('In-app')
            ->assertSee('Email')
            ->assertSee('Mobile')
            /* Internal event slugs are never part of the customer screen. */
            ->assertDontSee('new_review_detected')
            ->assertDontSee('risky_review_detected')
            ->assertDontSee('reply_draft_needs_approval')
            ->assertDontSee('Metadata');

        Livewire::test(NotificationChannelsWidget::class)
            ->assertOk()
            ->assertSee('Delivery channels')
            ->assertSee('In-app')
            ->assertSee('Email')
            ->assertSee('Slack')
            ->assertSee('Teams');
    }

    public function test_category_toggle_writes_the_whole_event_family(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $this->act($tenant, $admin);

        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->call('toggle', CustomerNotificationCategory::CUSTOMER_PROBLEMS, AlertNotificationChannel::EMAIL)
            ->assertOk();

        $service = app(AlertNotificationPreferenceService::class);
        /*
         * Step 37C.1 — the matrix opens on the signed-in person, so the toggle
         * writes that person's rules; workspace defaults stay selectable.
         */
        $this->assertTrue($service->categoryChannelEnabled($tenant, $admin, AlertNotificationChannel::EMAIL, CustomerNotificationCategory::CUSTOMER_PROBLEMS));

        /* Every duplicated review event shares the customer decision. */
        foreach ([
            GreplioAlertType::NEW_REVIEW_DETECTED,
            GreplioAlertType::NEW_LOW_RATING_REVIEW,
            GreplioAlertType::NEGATIVE_REVIEW_DETECTED,
        ] as $eventType) {
            $this->assertDatabaseHas(AlertNotificationPreference::class, [
                'tenant_id' => $tenant->id,
                'user_id' => $admin->id,
                'channel' => AlertNotificationChannel::EMAIL,
                'alert_type' => $eventType,
                'enabled' => true,
            ]);
        }

        /* Workspace defaults are still one selection away and write workspace rows. */
        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->call('selectMember', '')
            ->call('toggle', CustomerNotificationCategory::CUSTOMER_PROBLEMS, AlertNotificationChannel::EMAIL)
            ->assertOk();

        $this->assertTrue($service->categoryChannelEnabled($tenant, null, AlertNotificationChannel::EMAIL, CustomerNotificationCategory::CUSTOMER_PROBLEMS));
    }

    public function test_member_override_does_not_change_workspace_defaults(): void
    {
        [$tenant, $admin, $location] = $this->fixture();
        $member = $this->createUser($tenant, attributes: ['email' => 'override@example.test']);
        $this->act($tenant, $admin);

        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->call('selectMember', (string) $member->id)
            ->call('toggle', CustomerNotificationCategory::GOOGLE_PROFILE, AlertNotificationChannel::EMAIL)
            ->assertOk();

        $service = app(AlertNotificationPreferenceService::class);

        $this->assertTrue($service->categoryChannelEnabled($tenant, $member, AlertNotificationChannel::EMAIL, CustomerNotificationCategory::GOOGLE_PROFILE));
        $this->assertFalse($service->categoryChannelEnabled($tenant, null, AlertNotificationChannel::EMAIL, CustomerNotificationCategory::GOOGLE_PROFILE));
    }

    public function test_legacy_stored_event_stays_editable_without_validation_errors(): void
    {
        [$tenant, $admin, $location] = $this->fixture();

        $preference = AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => null,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioAlertType::NEW_REVIEW_DETECTED,
            'enabled' => true,
        ]);

        $this->act($tenant, $admin);

        /* Opening an existing preference must not report an invalid event type. */
        Livewire::test(EditAlertNotificationPreference::class, ['record' => $preference->id])
            ->assertOk()
            ->assertFormSet(['alert_type' => GreplioAlertType::NEW_REVIEW_DETECTED])
            ->assertHasNoFormErrors()
            ->fillForm(['enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse((bool) $preference->refresh()->enabled);
        $this->assertArrayHasKey(
            GreplioAlertType::NEW_REVIEW_DETECTED,
            AlertNotificationPreferenceResource::eventOptions(),
        );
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
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $admin, $location];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(Tenant $tenant, Location $location, array $attributes = []): ReputationTask
    {
        return ReputationTask::query()->create($attributes + [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Staff task',
            'source' => 'manual',
            'source_key' => 'manual:'.Str::random(8),
            'metadata' => ['priority' => 'normal'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function profileTask(Tenant $tenant, Location $location, string $condition, array $attributes = []): ReputationTask
    {
        return $this->task($tenant, $location, $attributes + [
            'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
            'title' => 'Add website to Google profile',
            'source' => 'business_profile_snapshot',
            'source_key' => 'recommended:business_profile:'.$condition,
            'metadata' => ['priority' => 'normal', 'condition' => $condition],
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
