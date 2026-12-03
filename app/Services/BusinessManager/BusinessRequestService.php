<?php

namespace App\Services\BusinessManager;

use App\Jobs\SendBusinessRequestEmail;
use App\Models\BusinessAction;
use App\Models\BusinessAiState;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessManagerEvent;
use App\Models\BusinessRequest;
use App\Models\BusinessRequestRecipient;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileAuthorizationService;
use App\Services\ProfileOptimization\ProfileChangeValidator;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BusinessRequestService
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly BusinessContextService $context,
    ) {}

    /**
     * @param  array<string, mixed>  $requestedInformation
     * @param  Collection<int, User>|null  $recipients
     */
    public function create(
        Location $location,
        string $type,
        string $reason,
        array $requestedInformation,
        ?BusinessGrowthPlan $plan = null,
        ?BusinessAction $action = null,
        ?Collection $recipients = null,
        string $riskLevel = 'low',
    ): BusinessRequest {
        $requestedInformation = $this->bindDisplayedProposals($location, $type, $requestedInformation, $action);
        $equivalentPending = $this->equivalentPending($location, $type, $requestedInformation);

        if ($equivalentPending instanceof BusinessRequest) {
            return $equivalentPending;
        }

        $dedupe = $this->dedupeKey($location, $type, $requestedInformation);
        $existing = BusinessRequest::query()
            ->where('dedupe_key', $dedupe)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();

        if ($existing instanceof BusinessRequest) {
            return $existing;
        }

        if (BusinessRequest::query()->where('dedupe_key', $dedupe)->exists()) {
            $dedupe = hash('sha256', $dedupe.'|'.Str::uuid());
        }

        $recipients ??= $this->recipients($location);

        $request = DB::transaction(function () use ($location, $type, $reason, $requestedInformation, $plan, $action, $recipients, $riskLevel, $dedupe): BusinessRequest {
            $request = BusinessRequest::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'business_growth_plan_id' => $plan?->getKey(),
                'business_action_id' => $action?->getKey(),
                'request_type' => $type,
                'status' => 'pending',
                'reason' => $reason,
                'requested_information' => $requestedInformation,
                'risk_level' => $riskLevel,
                'dedupe_key' => $dedupe,
                'expires_at' => now()->addDays(max(1, (int) config('services.business_manager.request_expiry_days', 14))),
            ]);

            foreach ($recipients as $recipient) {
                $request->recipients()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $recipient->getKey(),
                    'delivery_status' => 'pending',
                ]);
            }

            BusinessManagerEvent::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'event' => 'business_request_created',
                'subject_type' => $request->getMorphClass(),
                'subject_id' => $request->getKey(),
                'data' => ['type' => $type, 'recipient_count' => $recipients->count()],
            ]);

            return $request;
        });

        if (config('mail.default') !== 'array') {
            $request->recipients()
                ->where('delivery_status', 'pending')
                ->get()
                ->each(fn (BusinessRequestRecipient $recipient) => SendBusinessRequestEmail::dispatch($recipient->getKey())
                    ->onQueue('notifications'));
        }

        return $request;
    }

    public function secureUrl(BusinessRequestRecipient $recipient): string
    {
        return URL::temporarySignedRoute(
            'business-requests.show',
            $recipient->request->expires_at ?? now()->addDays(14),
            ['requestUuid' => $recipient->request->uuid, 'recipientUuid' => $recipient->uuid],
        );
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function complete(BusinessRequestRecipient $recipient, array $response): BusinessRequest
    {
        if (data_get($recipient->request?->requested_information, 'input_type') === 'adaptive_review') {
            return $this->completeAdaptiveReview($recipient, $response);
        }

        /** @var array{0: BusinessRequest, 1: BusinessRequestRecipient, 2: array<string, string>} $result */
        $result = DB::transaction(function () use ($recipient, $response): array {
            $lockedRecipient = BusinessRequestRecipient::query()
                ->whereKey($recipient->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $request = BusinessRequest::query()
                ->whereKey($lockedRecipient->business_request_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $request->isPending()) {
                return [$request->refresh(), $lockedRecipient, []];
            }

            $allowedFields = collect(data_get($request->requested_information, 'fields', []))
                ->filter(fn ($field): bool => is_string($field) && $field !== '')
                ->all();
            $fields = collect(is_array($response['fields'] ?? null) ? $response['fields'] : [])
                ->filter(fn ($value, string $key): bool => in_array($key, $allowedFields, true)
                    && is_scalar($value)
                    && filled($value))
                ->map(fn ($value): string => (string) $value)
                ->all();
            $isProfileApproval = $request->request_type === 'profile_change_approval';

            // Authorize while the request is still pending. If the displayed proposal
            // is stale, roll back without consuming the customer's approval link.
            if ($isProfileApproval) {
                if (! in_array($fields['decision'] ?? null, ['approve', 'request_changes', 'defer'], true)) {
                    throw ValidationException::withMessages([
                        'decision' => __('Please choose whether to approve or request changes.'),
                    ]);
                }

                app(ProfileAuthorizationService::class)
                    ->handle($request, $lockedRecipient, $fields);
            }

            $request->forceFill([
                'status' => 'completed',
                'completed_at' => now(),
                'completed_by' => $lockedRecipient->user_id,
                'response' => $response,
            ])->save();
            $lockedRecipient->forceFill([
                'delivery_status' => 'completed',
                'completed_at' => now(),
            ])->save();
            $request->recipients()
                ->whereKeyNot($lockedRecipient->getKey())
                ->update(['delivery_status' => 'cancelled']);
            $action = BusinessAction::query()
                ->whereKey($request->business_action_id)
                ->lockForUpdate()
                ->first();

            if ($action instanceof BusinessAction && ! $isProfileApproval) {
                $action->forceFill([
                    'status' => $action->registry_key === 'upload_business_photo'
                        ? 'awaiting_customer' : 'completed',
                ])->save();
            }

            if (! $isProfileApproval) {
                if ($action instanceof BusinessAction
                    && $action->registry_key === 'confirm_attribute'
                    && in_array($fields['decision'] ?? null, ['yes', 'no'], true)) {
                    $attributeId = (string) data_get($action->current_value, 'attribute_id');

                    if ($attributeId !== '') {
                        $this->context->putFact(
                            $request->location,
                            'attribute:'.$attributeId,
                            ['confirmed_state' => $fields['decision'] === 'yes'],
                            'attributes',
                            BusinessFact::CUSTOMER_CONFIRMED,
                            'business_request:'.$request->uuid,
                            $request->request_type,
                            now(),
                            confirmedAt: now(),
                            freshUntil: now()->addYear(),
                        );
                    }
                }

                foreach ($fields as $key => $value) {
                    if (in_array($key, ['decision', 'comment'], true)) {
                        continue;
                    }

                    $this->context->putFact(
                        $request->location,
                        $key,
                        ['text' => $value],
                        'customer_confirmation',
                        BusinessFact::CUSTOMER_CONFIRMED,
                        'business_request:'.$request->uuid,
                        $request->request_type,
                        now(),
                        confirmedAt: now(),
                        freshUntil: now()->addYear(),
                    );
                }
            }

            BusinessManagerEvent::query()->create([
                'tenant_id' => $request->tenant_id,
                'location_id' => $request->location_id,
                'actor_id' => $lockedRecipient->user_id,
                'event' => 'business_request_completed',
                'subject_type' => $request->getMorphClass(),
                'subject_id' => $request->getKey(),
                'data' => ['response_fields' => array_keys($fields)],
            ]);

            return [$request->refresh(), $lockedRecipient, $fields];
        });

        [$request] = $result;

        return $request->refresh();
    }

    /**
     * @param  array<string, array<string, string>>  $responses
     */
    public function saveAdaptiveProgress(BusinessRequestRecipient $recipient, array $responses): BusinessRequest
    {
        return DB::transaction(function () use ($recipient, $responses): BusinessRequest {
            $lockedRecipient = BusinessRequestRecipient::query()
                ->whereKey($recipient->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $request = BusinessRequest::query()
                ->whereKey($lockedRecipient->business_request_id)
                ->with('location')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $request->isPending()) {
                return $request;
            }

            $user = User::query()->find($lockedRecipient->user_id);
            $location = $request->location;

            if (! $user instanceof User
                || ! $location instanceof Location
                || ! $this->access->canManage($user, $location)
                || ! $location->isGoogleConnected()) {
                throw ValidationException::withMessages([
                    'authorization' => __('I could not verify current permission to manage this location. Please contact Greplio.'),
                ]);
            }

            $definitions = collect((array) data_get($request->requested_information, 'items', []))
                ->filter(fn ($item): bool => is_array($item) && filled($item['id'] ?? null))
                ->keyBy('id');
            $saved = [];

            foreach ($responses as $itemId => $submitted) {
                $definition = $definitions->get((string) $itemId);
                $decision = is_array($submitted) ? (string) ($submitted['decision'] ?? '') : '';

                if (! is_array($definition) || ! in_array($decision, (array) ($definition['options'] ?? []), true)) {
                    continue;
                }

                $saved[(string) $itemId] = [
                    'decision' => $decision,
                    'comment' => mb_substr(trim((string) ($submitted['comment'] ?? '')), 0, 1000),
                    'correction' => mb_substr(trim((string) ($submitted['correction'] ?? '')), 0, 2000),
                    'processing_status' => 'draft',
                ];
            }

            $existingResponse = (array) $request->response;
            $existingItems = (array) ($existingResponse['items'] ?? []);

            foreach ($saved as $itemId => $item) {
                $status = (string) data_get($existingItems, $itemId.'.processing_status', 'draft');

                // Saving a draft must never undo a processed decision from another manager.
                if (in_array($status, ['draft', 'deferred', 'unknown', 'failed'], true)) {
                    $existingItems[$itemId] = $item;
                }
            }

            $request->forceFill([
                'response' => [
                    ...$existingResponse,
                    'items' => $existingItems,
                    'progress_saved_at' => now()->toIso8601String(),
                ],
            ])->save();
            BusinessManagerEvent::query()->create([
                'tenant_id' => $request->tenant_id,
                'location_id' => $request->location_id,
                'actor_id' => $user->getKey(),
                'event' => 'adaptive_profile_review_progress_saved',
                'subject_type' => $request->getMorphClass(),
                'subject_id' => $request->getKey(),
                'data' => ['item_ids' => array_keys($saved)],
            ]);

            return $request->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function completeAdaptiveReview(BusinessRequestRecipient $recipient, array $response): BusinessRequest
    {
        // Persist the intended decisions without claiming that their effects completed.
        $result = DB::transaction(function () use ($recipient, $response): array {
            $lockedRecipient = BusinessRequestRecipient::query()
                ->whereKey($recipient->getKey())->lockForUpdate()->firstOrFail();
            $request = BusinessRequest::query()
                ->whereKey($lockedRecipient->business_request_id)
                ->with('location')->lockForUpdate()->firstOrFail();

            if (! $request->isPending()) {
                return ['request' => $request, 'user' => null, 'responses' => []];
            }

            $user = User::query()->find($lockedRecipient->user_id);
            $location = $request->location;
            $state = $location instanceof Location
                ? BusinessAiState::query()->where('location_id', $location->getKey())->first()
                : null;

            if (! $user instanceof User
                || ! $location instanceof Location
                || ! $this->access->canManage($user, $location)
                || ! $location->isGoogleConnected()
                || $state?->isPaused()) {
                throw ValidationException::withMessages([
                    'authorization' => __('I could not verify current permission to manage this location. Please contact Greplio.'),
                ]);
            }

            $definitions = collect((array) data_get($request->requested_information, 'items', []))
                ->filter(fn ($item): bool => is_array($item) && filled($item['id'] ?? null))
                ->keyBy('id');
            $stored = (array) data_get($request->response, 'items', []);
            $submittedItems = (array) ($response['items'] ?? []);
            $pending = [];

            // A saved draft becomes actionable on submit; processed items cannot be overwritten.
            foreach ([...$stored, ...$submittedItems] as $itemId => $submitted) {
                $definition = $definitions->get((string) $itemId);

                if (! is_array($definition) || ! is_array($submitted)) {
                    continue;
                }

                $decision = (string) ($submitted['decision'] ?? '');

                if (! in_array($decision, (array) ($definition['options'] ?? []), true)) {
                    continue;
                }

                $previous = (array) ($stored[$itemId] ?? []);
                $previousStatus = (string) ($previous['processing_status'] ?? 'draft');

                if (! in_array($previousStatus, ['draft', 'deferred', 'unknown', 'failed'], true)) {
                    if ($decision !== (string) ($previous['decision'] ?? '')) {
                        throw ValidationException::withMessages([
                            'items' => __('This answer was already processed. Refresh before making another change.'),
                        ]);
                    }

                    continue;
                }

                $pending[(string) $itemId] = [
                    'decision' => $decision,
                    'comment' => mb_substr(trim((string) ($submitted['comment'] ?? '')), 0, 1000),
                    'correction' => mb_substr(trim((string) ($submitted['correction'] ?? '')), 0, 2000),
                    'value' => mb_substr(trim((string) ($submitted['value'] ?? '')), 0, 750),
                    'values' => array_values((array) ($submitted['values'] ?? [])),
                    'url' => mb_substr(trim((string) ($submitted['url'] ?? '')), 0, 2048),
                    'phone' => mb_substr(trim((string) ($submitted['phone'] ?? '')), 0, 30),
                    'hours' => (array) ($submitted['hours'] ?? []),
                    'media' => $submitted['media'] ?? null,
                ];
                $stored[(string) $itemId] = [
                    ...$pending[(string) $itemId],
                    'processing_status' => 'draft',
                ];
            }

            if ($pending === []) {
                throw ValidationException::withMessages([
                    'items' => __('Please save at least one new decision or skip this review for now.'),
                ]);
            }

            $request->forceFill(['response' => [
                ...(array) $request->response,
                'submitted_at' => now()->toIso8601String(),
                'items' => $stored,
            ]])->save();

            return ['request' => $request, 'user' => $user, 'responses' => $pending];
        });

        if (! $result['user'] instanceof User) {
            return $result['request']->refresh();
        }

        // Each item is committed independently; a later exception leaves earlier answers durable.
        foreach ($result['responses'] as $itemId => $submitted) {
            DB::transaction(function () use ($result, $itemId, $submitted): void {
                $request = BusinessRequest::query()
                    ->whereKey($result['request']->getKey())
                    ->with('location')->lockForUpdate()->firstOrFail();
                $user = User::query()->find($result['user']->getKey());
                $location = $request->location;
                $state = $location instanceof Location
                    ? BusinessAiState::query()->where('location_id', $location->getKey())->first()
                    : null;

                if (! $request->isPending() || ! $user instanceof User
                    || ! $location instanceof Location
                    || ! $this->access->canManage($user, $location)
                    || ! $location->isGoogleConnected() || $state?->isPaused()) {
                    throw ValidationException::withMessages([
                        'authorization' => __('This review is no longer authorized. No new changes were approved.'),
                    ]);
                }

                $prior = (string) data_get($request->response, 'items.'.$itemId.'.processing_status', 'draft');

                if (! in_array($prior, ['draft', 'deferred', 'unknown', 'failed'], true)) {
                    return;
                }

                $this->processAdaptiveReviewItem($request, $user, (string) $itemId, $submitted);
                $this->recordAdaptiveReviewResults($request, [(string) $itemId]);
            });
        }

        // A partial submission remains available to other authorized managers.
        return DB::transaction(function () use ($result): BusinessRequest {
            $request = BusinessRequest::query()
                ->whereKey($result['request']->getKey())
                ->lockForUpdate()->firstOrFail();
            $definitions = collect((array) data_get($request->requested_information, 'items', []))
                ->pluck('id')->filter()->values()->all();
            $responses = (array) data_get($request->response, 'items', []);
            $resolved = $definitions !== [] && collect($definitions)->every(
                fn ($id): bool => filled(data_get($responses, $id.'.decision'))
                    && ! in_array((string) data_get($responses, $id.'.processing_status'), [
                        'draft', 'deferred', 'unknown', 'failed', 'processing', 'awaiting_follow_up', '',
                    ], true),
            );

            if ($resolved && $request->isPending()) {
                $request->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'completed_by' => $result['user']->getKey(),
                ])->save();
                $request->recipients()->update([
                    'delivery_status' => 'completed',
                    'completed_at' => now(),
                ]);
            }

            BusinessManagerEvent::query()->create([
                'tenant_id' => $request->tenant_id,
                'location_id' => $request->location_id,
                'actor_id' => $result['user']->getKey(),
                'event' => $resolved ? 'adaptive_profile_review_completed' : 'adaptive_profile_review_partially_processed',
                'subject_type' => $request->getMorphClass(),
                'subject_id' => $request->getKey(),
                'data' => ['processed_item_ids' => array_keys($result['responses'])],
            ]);

            return $request->refresh();
        });
    }

    /**
     * @param  array<string, string>  $submitted
     */
    private function processAdaptiveReviewItem(
        BusinessRequest $request,
        User $user,
        string $itemId,
        array $submitted,
    ): void {
        $item = collect((array) data_get($request->requested_information, 'items', []))
            ->firstWhere('id', $itemId);

        if (! is_array($item)) {
            throw ValidationException::withMessages([
                'items' => __('This review item is no longer available.'),
            ]);
        }

        $action = BusinessAction::query()
            ->whereKey($item['action_id'] ?? null)
            ->whereBelongsTo($request->location)
            ->first();

        if (($item['kind'] ?? null) === 'profile_change') {
            if (! $action instanceof BusinessAction) {
                throw ValidationException::withMessages([
                    'items' => __('The proposed Google change is no longer available.'),
                ]);
            }

            if ((string) $submitted['decision'] === 'approve') {
                $expected = (string) ($item['proposal_fingerprint'] ?? '');
                $actual = app(ProfileChangeValidator::class)->reviewFingerprint($action);

                if ($expected === '' || ! hash_equals($expected, $actual)) {
                    throw new ProfileOptimizationException(
                        'stale_displayed_proposal',
                        'This proposal changed after the review was prepared. Please request a fresh approval.',
                    );
                }
            }

            app(ProfileAuthorizationService::class)->authorizeAction(
                $action,
                $user,
                (string) $submitted['decision'],
                filled($submitted['comment']) ? $submitted['comment'] : null,
            );

            if ($action->refresh()->status === 'approved') {
                $action->forceFill([
                    'authorization_request_id' => $request->getKey(),
                ])->save();
            }

            return;
        }

        if (($item['kind'] ?? null) !== 'fact_confirmation') {
            throw ValidationException::withMessages([
                'items' => __('This review item cannot be processed.'),
            ]);
        }

        $decision = (string) $submitted['decision'];

        if (in_array($decision, ['defer', 'not_sure'], true)) {
            $action?->forceFill([
                'status' => $decision === 'defer' ? 'deferred' : 'awaiting_customer',
            ])->save();

            return;
        }

        $factKey = (string) ($item['fact_key'] ?? '');

        if ($factKey === '') {
            // A promised photo is not an uploaded photo or a confirmed business fact.
            if ($action?->registry_key === 'upload_business_photo') {
                $action->forceFill(['status' => 'awaiting_customer'])->save();

                return;
            }

            throw ValidationException::withMessages([
                'items' => __('The business fact for this review item is not available.'),
            ]);
        }

        $value = match (true) {
            ($item['input_type'] ?? null) === 'phone' && $decision === 'yes' => ['text' => $submitted['phone'] ?? ''],
            ($item['input_type'] ?? null) === 'url' && $decision === 'yes' => ['uri' => $submitted['url'] ?? ''],
            ($item['input_type'] ?? null) === 'hours' && $decision === 'confirm' => ['periods' => (array) ($submitted['hours'] ?? [])],
            ($item['input_type'] ?? null) === 'media' && $decision === 'yes' => ['path' => $submitted['media'] ?? null],
            ($item['input_type'] ?? null) === 'enum' && $decision === 'yes' => ['value' => $submitted['value'] ?? ''],
            ($item['input_type'] ?? null) === 'multi_enum' && $decision === 'yes' => ['values' => array_values((array) ($submitted['values'] ?? []))],
            in_array($decision, ['yes', 'confirm'], true) => (array) ($item['yes_value'] ?? ['confirmed' => true]),
            $decision === 'no' => (array) ($item['no_value'] ?? ['confirmed' => false]),
            $decision === 'correct' => ['text' => $submitted['correction'] ?? ''],
            default => null,
        };

        if (! is_array($value) || ($decision === 'correct' && blank($value['text'] ?? null))) {
            throw ValidationException::withMessages([
                'items' => __('Please provide a valid answer before saving this fact.'),
            ]);
        }

        $this->context->putFact(
            $request->location,
            $factKey,
            $value,
            (string) ($item['field'] ?? 'customer_confirmation'),
            BusinessFact::CUSTOMER_CONFIRMED,
            'business_request:'.$request->uuid.'#'.$itemId,
            $request->request_type,
            now(),
            confirmedAt: now(),
            freshUntil: now()->addYear(),
        );
        $action?->forceFill([
            'status' => 'completed',
            'execution_status' => 'not_applicable',
        ])->save();
    }

    /**
     * @param  array<int, string>  $processedItemIds
     */
    private function recordAdaptiveReviewResults(BusinessRequest $request, array $processedItemIds): void
    {
        $request->refresh();
        $response = (array) $request->response;
        $items = (array) ($response['items'] ?? []);

        foreach ($processedItemIds as $itemId) {
            $item = collect((array) data_get($request->requested_information, 'items', []))
                ->firstWhere('id', $itemId);
            $submitted = (array) ($items[$itemId] ?? []);
            $action = BusinessAction::query()->find(data_get($item, 'action_id'));

            $items[$itemId] = [
                ...$submitted,
                'processing_status' => match (true) {
                    ($item['kind'] ?? null) === 'fact_confirmation' && blank($item['fact_key'] ?? null) => 'awaiting_follow_up',
                    (string) ($submitted['decision'] ?? '') === 'defer' => 'deferred',
                    (string) ($submitted['decision'] ?? '') === 'not_sure' => 'unknown',
                    $action?->status === 'approved' => 'approved_for_future_execution',
                    $action?->status === 'needs_confirmation' => 'changes_requested_or_not_approved',
                    in_array((string) ($submitted['decision'] ?? ''), ['yes', 'confirm', 'no', 'correct'], true) => 'saved',
                    default => 'recorded',
                },
            ];
        }

        $request->forceFill([
            'response' => [...$response, 'items' => $items],
        ])->save();
    }

    public function cancel(BusinessRequest $request): void
    {
        if ($request->status !== 'pending') {
            return;
        }

        $request->forceFill(['status' => 'cancelled'])->save();
        $request->recipients()->update(['delivery_status' => 'cancelled']);
    }

    public function expire(BusinessRequest $request): void
    {
        if ($request->status !== 'pending' || $request->expires_at?->isFuture()) {
            return;
        }

        $request->forceFill(['status' => 'expired'])->save();
        $request->recipients()->update(['delivery_status' => 'expired']);
    }

    /**
     * @return Collection<int, User>
     */
    public function recipients(Location $location): Collection
    {
        $tenant = $location->tenant;

        if ($tenant === null) {
            return collect();
        }

        return $tenant->users()
            ->get()
            ->filter(fn (User $user): bool => $this->access->isTenantAdmin($user, $tenant)
                || ($this->access->canAccess($user, $location) && $this->access->canManage($user, $location)))
            ->values();
    }

    /**
     * Pin the exact proposal presented to the customer, independently of later action edits.
     *
     * @param  array<string, mixed>  $requestedInformation
     * @return array<string, mixed>
     */
    private function bindDisplayedProposals(
        Location $location,
        string $type,
        array $requestedInformation,
        ?BusinessAction $action,
    ): array {
        $validator = app(ProfileChangeValidator::class);

        if ($type === 'profile_change_approval' && $action instanceof BusinessAction
            && $action->location_id === $location->getKey()
            && $action->tenant_id === $location->tenant_id) {
            $requestedInformation['proposal_fingerprint'] = $validator->reviewFingerprint($action);
            $requestedInformation['exact_proposed_value'] = $action->proposed_value;
            $requestedInformation['current_value_hash'] = $action->current_value_hash;
        }

        if ($type !== 'adaptive_profile_review') {
            return $requestedInformation;
        }

        $requestedInformation['items'] = collect((array) ($requestedInformation['items'] ?? []))
            ->map(function (mixed $item) use ($location, $validator): mixed {
                if (! is_array($item) || ($item['kind'] ?? '') !== 'profile_change') {
                    return $item;
                }

                $candidate = BusinessAction::query()
                    ->whereKey($item['action_id'] ?? null)
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->getKey())
                    ->first();

                if (! $candidate instanceof BusinessAction) {
                    return $item;
                }

                return [
                    ...$item,
                    'proposal_fingerprint' => $validator->reviewFingerprint($candidate),
                    'exact_proposed_value' => $candidate->proposed_value,
                    'current_value_hash' => $candidate->current_value_hash,
                ];
            })
            ->values()
            ->all();

        return $requestedInformation;
    }

    /**
     * @param  array<string, mixed>  $requestedInformation
     */
    private function dedupeKey(Location $location, string $type, array $requestedInformation): string
    {
        $canonical = Arr::only($requestedInformation, [
            'fields',
            'input_type',
            'question',
            'current_display',
            'proposed_display',
            'attribute_id',
            'version',
            'proposal_fingerprint',
            'items',
        ]);

        if (isset($canonical['fields']) && is_array($canonical['fields'])) {
            sort($canonical['fields']);
        }

        if (isset($canonical['items']) && is_array($canonical['items'])) {
            $canonical['items'] = collect($canonical['items'])
                ->map(function (array $item): array {
                    ksort($item);

                    return Arr::only($item, ['id', 'kind', 'action_id', 'field', 'fact_key', 'options', 'proposal_fingerprint']);
                })
                ->sortBy('id')
                ->values()
                ->all();
        }

        return hash('sha256', implode('|', [
            $location->getKey(),
            $type,
            json_encode($canonical, JSON_THROW_ON_ERROR),
        ]));
    }

    /**
     * @param  array<string, mixed>  $requestedInformation
     */
    private function equivalentPending(
        Location $location,
        string $type,
        array $requestedInformation,
    ): ?BusinessRequest {
        $candidate = Arr::only($requestedInformation, [
            'fields',
            'input_type',
            'question',
            'current_display',
            'proposed_display',
            'attribute_id',
            'version',
            'proposal_fingerprint',
            'items',
        ]);
        $fields = (array) ($candidate['fields'] ?? []);
        sort($fields);
        $candidate['fields'] = $fields;
        $candidate['items'] = collect((array) ($candidate['items'] ?? []))
            ->map(fn (array $item): array => collect($item)
                ->only(['id', 'kind', 'action_id', 'field', 'fact_key', 'options', 'proposal_fingerprint'])
                ->sortKeys()
                ->all())
            ->sortBy('id')
            ->values()
            ->all();
        ksort($candidate);

        return BusinessRequest::query()
            ->whereBelongsTo($location)
            ->where('request_type', $type)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->get()
            ->first(function (BusinessRequest $request) use ($candidate): bool {
                $existing = Arr::only((array) $request->requested_information, array_keys($candidate));
                $existingFields = (array) ($existing['fields'] ?? []);
                sort($existingFields);
                $existing['fields'] = $existingFields;
                $existing['items'] = collect((array) ($existing['items'] ?? []))
                    ->map(fn (array $item): array => collect($item)
                        ->only(['id', 'kind', 'action_id', 'field', 'fact_key', 'options', 'proposal_fingerprint'])
                        ->sortKeys()
                        ->all())
                    ->sortBy('id')
                    ->values()
                    ->all();
                ksort($existing);

                return $existing === $candidate;
            });
    }
}
