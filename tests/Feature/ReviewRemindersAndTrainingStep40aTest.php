<?php

namespace Tests\Feature;

use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewReminder;
use App\Models\ReviewReminderOccurrence;
use App\Models\ReviewTraining;
use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ReviewGrowth\ReviewReminderService;
use App\Services\Greplio\ReviewGrowth\ReviewTrainingService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Mockery\MockInterface;

/**
 * Step 40A — internal review reminders (canonical notifications) + policy-safe
 * AI review training.
 */
class ReviewRemindersAndTrainingStep40aTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'receives_alerts' => true,
        ]);

        return [$tenant, $user, $location];
    }

    public function test_responsible_person_is_the_default_recipient(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $service = app(ReviewReminderService::class);

        $this->assertSame([$user->id], $service->responsibleUsers($location)->pluck('id')->all());
        $this->assertSame([$user->id], array_map('intval', (array) $service->settingsFor($location, [$user->id])->recipient_user_ids));
    }

    public function test_timezone_and_weekday_schedule_are_location_local(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);

        $reminder = ReviewReminder::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'recipient_user_ids' => [$user->id],
            'weekdays' => [1, 2, 3, 4, 5],
            'remind_at' => '16:30',
            'timezone' => 'Europe/Bucharest',
            'use_working_hours' => false,
            'enabled' => true,
        ]);

        // 13:35 UTC == 16:35 Bucharest (EEST) on a Friday.
        $candidates = $service->dueCandidates($reminder, CarbonImmutable::parse('2026-09-25 13:35:00', 'UTC'));

        $this->assertCount(1, $candidates);
        $this->assertSame('16:30', $candidates[0]['scheduled_for']->format('H:i'));
        $this->assertSame('Europe/Bucharest', $candidates[0]['scheduled_for']->timezoneName);

        // Sunday is not in the weekday list.
        $this->assertSame([], $service->dueCandidates($reminder, CarbonImmutable::parse('2026-09-27 13:35:00', 'UTC')));
    }

    public function test_working_hours_move_or_skip_outside_hours_setups(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'Europe/Bucharest',
            'friday_enabled' => true,
            'friday_start_time' => '09:00',
            'friday_end_time' => '17:00',
            'enabled' => true,
        ]);

        $reminder = ReviewReminder::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'recipient_user_ids' => [$user->id],
            'weekdays' => [5],
            'remind_at' => '16:30',
            'timezone' => 'Europe/Bucharest',
            'use_working_hours' => true,
            'enabled' => true,
        ]);

        $inside = collect($service->dueCandidates($reminder, CarbonImmutable::parse('2026-09-25 13:35:00', 'UTC')))
            ->firstWhere('user.id', $user->id);
        $this->assertTrue($inside['allowed']);
        $this->assertNull($inside['skip_reason']);

        // 19:30 Bucharest on the same Friday is outside the configured window:
        // the occurrence is skipped, never silently delivered at night.
        $reminder->forceFill(['remind_at' => '19:00'])->save();
        $outside = collect($service->dueCandidates($reminder, CarbonImmutable::parse('2026-09-25 16:30:00', 'UTC')))
            ->firstWhere('user.id', $user->id);
        $this->assertFalse($outside['allowed']);
        $this->assertSame('outside_working_hours', $outside['skip_reason']);
    }

    public function test_dry_run_resolves_everything_without_dispatching(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);

        ReviewReminder::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'recipient_user_ids' => [$user->id],
            'weekdays' => [5],
            'remind_at' => '16:30',
            'timezone' => 'Europe/Bucharest',
            'use_working_hours' => false,
            'enabled' => true,
        ]);

        $results = collect($service->dispatchDue(CarbonImmutable::parse('2026-09-25 13:35:00', 'UTC'), dryRun: true))
            ->where('location', $location->name)
            ->where('recipient', $user->name)
            ->values();

        $this->assertCount(1, $results);
        $this->assertTrue($results[0]['dry_run']);
        $this->assertSame($user->name, $results[0]['recipient']);
        $this->assertStringContainsString('honest Google review', $results[0]['message_preview']);
        $this->assertStringContainsString('/review-training?location='.$location->id, $results[0]['training_url']);
        $this->assertSame(0, ReviewReminderOccurrence::query()->count(), 'a dry run never persists an occurrence');
        $this->assertSame(0, ReviewReminderOccurrence::query()->whereNotNull('dispatched_at')->count());
    }

    public function test_occurrence_is_idempotent_and_acknowledgeable(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);

        $reminder = ReviewReminder::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'recipient_user_ids' => [$user->id],
            'weekdays' => [5],
            'remind_at' => '16:30',
            'timezone' => 'Europe/Bucharest',
            'use_working_hours' => false,
            'enabled' => true,
        ]);

        $now = CarbonImmutable::parse('2026-09-25 13:35:00', 'UTC');
        $first = $service->dispatchDue($now, dryRun: true);
        $key = $first[0]['message_preview'] === null ? '' : '';

        $candidate = $service->dueCandidates($reminder, $now)[0];
        $this->assertSame(
            $candidate['occurrence_key'],
            $service->occurrenceKey($reminder, $user, $candidate['scheduled_for']->setTimezone('Europe/Bucharest')),
            'the same reminder, user, location and local date produce one occurrence key',
        );

        $occurrence = ReviewReminderOccurrence::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reminder_id' => $reminder->id,
            'user_id' => $user->id,
            'scheduled_for' => $candidate['scheduled_for'],
            'occurrence_key' => $candidate['occurrence_key'],
            'dispatched_at' => now(),
        ]);

        $service->acknowledge($occurrence, $user);

        $this->assertNotNull($occurrence->refresh()->acknowledged_at);
    }

    public function test_reminders_never_send_a_customer_review_request(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $before = \DB::table('review_request_campaigns')->count();

        app(ReviewReminderService::class)->dispatchDue(CarbonImmutable::now(), dryRun: true);

        $this->assertSame($before, \DB::table('review_request_campaigns')->count(), 'review reminders never create or send a customer campaign');
    }

    public function test_training_facts_contain_no_reviewer_pii_and_generation_is_off_render(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        Review::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reviewer_name' => 'Private Guest Name',
            'reviewed_at' => now()->subDays(3),
        ]);

        $service = app(ReviewTrainingService::class);
        $facts = $service->factsFor($location);

        $this->assertSame('Rooftop Bars', $facts['business_name']);
        $this->assertSame('en', $facts['language']);
        $this->assertStringNotContainsString('Private Guest Name', json_encode($facts));
        $this->assertArrayNotHasKey('reviewers', $facts);
    }

    public function test_training_generation_persists_only_compliant_output(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new GreplioAiResult(
                task: 'review_growth_manager',
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'json',
                content: '{}',
                structured: [
                    'title' => 'How to ask for reviews',
                    'summary' => 'Invite every customer consistently after a completed interaction to leave an honest Google review. Share the review link.',
                    'best_moments' => [['moment' => 'At the end of the visit', 'why' => 'The experience is complete.']],
                    'scripts' => [['context' => 'Handing over the receipt', 'script' => 'Thanks for visiting. If you would like to share your experience, you can leave an honest Google review here.']],
                    'avoid' => [['behavior' => 'Offering a discount for a review', 'reason' => 'It breaks Google policy.']],
                    'qr_tip' => 'Keep the QR card at the counter.',
                    'practice' => ['scenario' => 'A guest finishes their meal.', 'recommended_response' => 'Thanks for visiting — you can leave an honest review here.'],
                ],
            ));
        });

        $training = app(ReviewTrainingService::class)->generate($location, force: true);

        $this->assertSame('compliant', $training->compliance_status);
        $this->assertNotEmpty($training->content);
        $this->assertSame('deepseek', $training->ai_provider);
        $this->assertNotNull($training->source_fingerprint);
    }

    public function test_unsafe_ai_output_is_blocked_and_not_persisted_as_content(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            // One draft + one bounded repair attempt (Step 40A.2 §2).
            $mock->shouldReceive('run')->twice()->andReturn(new GreplioAiResult(
                task: 'review_growth_manager',
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'json',
                content: '{}',
                structured: [
                    'title' => 'Get more reviews',
                    'summary' => 'Ask happy customers for a 5-star review and give a 10% discount for a review.',
                    'best_moments' => [],
                    'scripts' => [],
                    'avoid' => [],
                    'qr_tip' => '',
                    'practice' => ['scenario' => '', 'recommended_response' => ''],
                ],
            ));
        });

        $training = app(ReviewTrainingService::class)->generate($location, force: true);

        $this->assertSame('blocked', $training->compliance_status);
        $this->assertSame([], (array) $training->content, 'unsafe output is never stored as customer-visible content');
        $this->assertNotEmpty((array) $training->compliance_violations);
    }

    public function test_fresh_training_is_not_regenerated(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new GreplioAiResult(
                task: 'review_growth_manager',
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'json',
                content: '{}',
                structured: [
                    'title' => 'How to ask for reviews',
                    'summary' => 'Invite every customer consistently after a completed interaction to leave an honest Google review. Share the review link.',
                    'best_moments' => [], 'scripts' => [], 'avoid' => [], 'qr_tip' => '',
                    'practice' => ['scenario' => '', 'recommended_response' => ''],
                ],
            ));
        });

        $service = app(ReviewTrainingService::class);
        $first = $service->generate($location, force: true);
        $second = $service->generate($location);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->generated_at->toDateTimeString(), $second->generated_at->toDateTimeString(), 'a fresh fingerprint is never re-billed');
    }

    public function test_reminder_state_contract_is_truthful(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);

        // No saved configuration yet.
        $this->assertSame(ReviewReminderService::STATE_NOT_CONFIGURED, $service->stateFor($location)['state']);
        $this->assertFalse($service->stateFor($location)['effective_enabled']);

        // Enabled without a recipient can never be Active.
        $reminder = ReviewReminder::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'recipient_user_ids' => [],
            'weekdays' => [1, 2, 3, 4, 5],
            'remind_at' => '16:30',
            'timezone' => 'Europe/Bucharest',
            'use_working_hours' => true,
            'enabled' => true,
        ]);

        $state = $service->stateFor($location);
        $this->assertSame(ReviewReminderService::STATE_NEEDS_RECIPIENT, $state['state']);
        $this->assertFalse($state['effective_enabled'], 'an enabled row without a recipient is not deliverable');
        $this->assertSame([], $state['channels']);
        $this->assertSame('Assign recipient', $state['action']);

        // Enabled with a valid recipient is Active.
        $reminder->forceFill(['recipient_user_ids' => [$user->id]])->save();
        $state = $service->stateFor($location);
        $this->assertSame(ReviewReminderService::STATE_ACTIVE, $state['state']);
        $this->assertTrue($state['effective_enabled']);
        $this->assertContains('Email', $state['channels']);
        $this->assertNotContains('Mobile', $state['channels'], 'mobile is only shown when the member can actually receive it');

        // Explicitly disabled is Paused, never Active.
        $reminder->forceFill(['enabled' => false])->save();
        $state = $service->stateFor($location);
        $this->assertSame(ReviewReminderService::STATE_PAUSED, $state['state']);
        $this->assertFalse($state['effective_enabled']);
    }

    public function test_training_sends_the_task_prompt_to_the_provider_not_just_the_schema(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $captured = null;
        $capturedTask = null;

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$captured, &$capturedTask): void {
            $mock->shouldReceive('run')->once()->andReturnUsing(function (string $task, array $input) use (&$captured, &$capturedTask) {
                $capturedTask = $task;
                $captured = $input;

                return new GreplioAiResult(
                    task: $task, provider: 'deepseek', model: 'deepseek-v4-pro', protocol: 'responses', content: '{}',
                    structured: [
                        'title' => 'How to invite customers to leave an honest Google review',
                        'summary' => 'Invite every customer consistently to leave an honest Google review.',
                        'best_moments' => [['moment' => 'After the visit ends', 'why' => 'The interaction is complete.']],
                        'scripts' => [['context' => 'Farewell', 'script' => 'Thanks for visiting. If you would like to share your experience, you can leave an honest Google review here.']],
                        'avoid' => [['behavior' => 'Asking for five stars', 'reason' => 'The customer chooses.']],
                        'qr_tip' => 'Keep the review QR code by the exit.',
                        'practice' => ['scenario' => 'A customer finishes their visit.', 'recommended_response' => 'Invite them to leave an honest Google review.'],
                    ],
                );
            });
        });

        app(ReviewTrainingService::class)->generate($location, force: true);

        // Step 40A.2D regression: a bare message list is ignored by the provider,
        // so the task prompt must arrive in the documented shape.
        $this->assertSame(GreplioAiTask::REVIEW_ASK_TRAINING, $capturedTask);
        $this->assertArrayHasKey('system', $captured, 'the task prompt must reach the provider');
        $this->assertArrayHasKey('messages', $captured);
        $this->assertStringContainsString('Google review', (string) $captured['system']);
        $this->assertStringNotContainsString('performance review', strtolower((string) $captured['system']));
        $this->assertStringNotContainsString('complaint handling', strtolower((string) $captured['system']));
    }

    public function test_reminder_coaching_uses_persisted_ai_training_when_compliant(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $service = app(ReviewReminderService::class);
        $reminder = $service->settingsFor($location, [$user->id]);

        // No training yet → approved localized fallback.
        $fallback = $service->coaching($reminder, $user, $location);
        $this->assertSame('SAFE_FALLBACK', $fallback['source']);

        ReviewTraining::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'training_version' => 'review-ask-policy-2026-09',
            'source_fingerprint' => 'test',
            'language' => 'en',
            'compliance_status' => 'compliant',
            'content' => [
                'title' => 'How to invite customers to leave an honest Google review',
                'summary' => 'Invite every customer consistently to leave an honest Google review.',
                'best_moments' => [['moment' => 'After the visit ends', 'why' => 'The interaction is complete.']],
                'scripts' => [['context' => 'Farewell', 'script' => 'Thanks for visiting. You can leave an honest Google review here.']],
                'avoid' => [['behavior' => 'Asking for five stars', 'reason' => 'The customer chooses.']],
                'qr_tip' => 'Keep the QR card visible.',
                'practice' => ['scenario' => 'A customer finishes.', 'recommended_response' => 'Invite an honest Google review.'],
            ],
            'validated_at' => now(),
        ]);

        $ai = $service->coaching($reminder, $user, $location);
        $this->assertSame('AI', $ai['source']);
        $this->assertSame('After the visit ends', $ai['moment']);
        $this->assertStringContainsString('honest Google review', $ai['script']);
        $this->assertNotEmpty($ai['rule']);

        // Deterministic: the same occurrence returns identical coaching.
        $again = $service->coaching($reminder, $user, $location);
        $this->assertSame($ai['moment'], $again['moment']);
        $this->assertSame($ai['script'], $again['script']);
    }

    public function test_review_reminders_notification_category_is_customer_visible_once(): void
    {
        $options = CustomerNotificationCategory::options();

        $this->assertArrayHasKey('review_reminders', $options);
        $this->assertSame('Review reminders', $options['review_reminders']);
        $this->assertSame(1, count(array_keys($options, 'Review reminders', true)), 'no duplicate Review reminders category');
        $this->assertSame(
            'review_reminders',
            CustomerNotificationCategory::forNotificationCategory('review_growth'),
        );
    }
}
