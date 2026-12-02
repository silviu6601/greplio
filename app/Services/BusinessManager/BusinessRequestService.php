<?php

namespace App\Services\BusinessManager;

use App\Jobs\SendBusinessRequestEmail;
use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessManagerEvent;
use App\Models\BusinessRequest;
use App\Models\BusinessRequestRecipient;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileAuthorizationService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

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
        $equivalentPending = $this->equivalentPending($location, $type, $requestedInformation);

        if ($equivalentPending instanceof BusinessRequest) {
            return $equivalentPending;
        }

        $dedupe = $this->dedupeKey($location, $type, $requestedInformation);
        $existing = BusinessRequest::query()->where('dedupe_key', $dedupe)->first();

        if ($existing instanceof BusinessRequest) {
            return $existing;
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

            if ($action instanceof BusinessAction) {
                $action->forceFill([
                    'status' => match (true) {
                        $isProfileApproval => 'awaiting_approval',
                        $action->registry_key === 'upload_business_photo' => 'awaiting_customer',
                        default => 'completed',
                    },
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

        [$request, $lockedRecipient, $fields] = $result;

        if ($request->request_type === 'profile_change_approval') {
            app(ProfileAuthorizationService::class)
                ->handle($request, $lockedRecipient, $fields);
        }

        return $request->refresh();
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
        ]);

        if (isset($canonical['fields']) && is_array($canonical['fields'])) {
            sort($canonical['fields']);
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
        ]);
        $fields = (array) ($candidate['fields'] ?? []);
        sort($fields);
        $candidate['fields'] = $fields;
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
                ksort($existing);

                return $existing === $candidate;
            });
    }
}
