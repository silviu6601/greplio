<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReputationTaskService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;

class ReputationTaskFoundationTest extends FeatureTest
{
    public function test_tenant_can_create_task_for_own_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $task = app(ReputationTaskService::class)->createForLocation($tenant, $location, [
            'task_type' => ReputationTaskType::CONFIRM_BUSINESS_HOURS,
            'title' => 'Confirm business hours',
            'description' => 'Check posted hours for accuracy.',
            'due_at' => now()->addDay(),
            'source' => 'manual',
        ]);

        $this->assertTrue($task->tenant->is($tenant));
        $this->assertTrue($task->location->is($location));
        $this->assertSame(ReputationTaskType::CONFIRM_BUSINESS_HOURS, $task->task_type);
        $this->assertSame(ReputationTaskStatus::OPEN, $task->status);
    }

    public function test_tenant_cannot_create_task_for_another_tenants_location(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->expectException(AuthorizationException::class);

        app(ReputationTaskService::class)->createForLocation($tenantA, $locationB, [
            'task_type' => ReputationTaskType::UPLOAD_GOOGLE_PHOTOS,
            'title' => 'Upload new Google photos',
        ]);
    }

    public function test_overdue_detection_works(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $overdueTask = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subHour(),
        ]);
        $futureTask = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->addHour(),
        ]);

        $updatedCount = app(ReputationTaskService::class)->detectOverdueTasks($tenant);

        $this->assertSame(1, $updatedCount);
        $this->assertSame(ReputationTaskStatus::OVERDUE, $overdueTask->refresh()->status);
        $this->assertSame(ReputationTaskStatus::OPEN, $futureTask->refresh()->status);
    }

    public function test_completing_task_sets_completed_at(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::IN_PROGRESS,
            'completed_at' => null,
        ]);

        $completedTask = app(ReputationTaskService::class)->markComplete($tenant, $task, 'proof/tasks/photo.jpg');

        $this->assertSame(ReputationTaskStatus::COMPLETED, $completedTask->status);
        $this->assertNotNull($completedTask->completed_at);
        $this->assertSame('proof/tasks/photo.jpg', $completedTask->proof_upload_path);
    }

    public function test_recommended_tasks_are_created_for_unanswered_reviews_and_open_risk_alerts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => false,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $tasks = app(ReputationTaskService::class)->createRecommendedTasksForLocation($tenant, $location);
        app(ReputationTaskService::class)->createRecommendedTasksForLocation($tenant, $location);

        $this->assertGreaterThanOrEqual(2, $tasks->count());
        $this->assertSame(1, ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('task_type', ReputationTaskType::REPLY_TO_REVIEWS)
            ->count());
        $this->assertSame(1, ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('task_type', ReputationTaskType::REVIEW_RISK_ALERTS)
            ->count());
    }

    public function test_reputation_task_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $tenantATask = ReputationTask::factory()->create([
            'location_id' => $locationA->id,
        ]);
        $tenantBTask = ReputationTask::factory()->create([
            'location_id' => $locationB->id,
        ]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $taskIds = ReputationTaskResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($taskIds->contains($tenantATask->id));
        $this->assertFalse($taskIds->contains($tenantBTask->id));
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
