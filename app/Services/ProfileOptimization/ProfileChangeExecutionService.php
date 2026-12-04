<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessManagerEvent;
use App\Services\BusinessManager\BusinessActionValidator;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProfileChangeExecutionService
{
    public function __construct(
        private readonly BusinessActionValidator $validator,
        private readonly ProfileChangeValidator $changeValidator,
        private readonly ProfileChangePayloadBuilder $payloads,
        private readonly GoogleProfileReadService $profiles,
        private readonly BundleSocialClient $client,
        private readonly ProfileExecutionAuthorizationService $authorizations,
    ) {}

    public function execute(BusinessAction $action): BusinessAction
    {
        if (! config('services.profile_optimization.public_write_enabled', false)) {
            throw new ProfileOptimizationException(
                'public_write_disabled',
                'Public Google profile writes are disabled in Phase 5.',
            );
        }

        $lock = Cache::lock('profile-change:'.$action->location_id, 120);

        if (! $lock->get()) {
            throw new ProfileOptimizationException('change_in_progress', 'Another profile change is already running.');
        }

        try {
            $action = DB::transaction(function () use ($action): BusinessAction {
                $locked = BusinessAction::query()
                    ->whereKey($action->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->authorizations->assertValid($locked);
                $this->validator->validateForExecution($locked);
                $this->changeValidator->validate($locked);

                return $locked;
            });
            $current = $this->profiles->refresh($action->location);
            $field = $this->fieldFor($action->registry_key);
            $currentValue = $this->payloads->fieldValue($current, $field);

            if (! hash_equals(
                (string) $action->current_value_hash,
                $this->changeValidator->currentValueHash($currentValue),
            )) {
                return $this->fail($action, 'stale_proposal', 'The current Google value changed after approval.');
            }

            $this->authorizations->assertValid($action);
            $action->forceFill([
                'status' => 'applying',
                'execution_status' => 'applying',
                'executed_at' => now(),
            ])->save();
            $request = $this->payloads->build($action);

            try {
                $this->send($action, $request);
            } catch (Throwable $exception) {
                $reconciled = $this->profiles->refresh($action->location);
                $readBack = $this->payloads->fieldValue($reconciled, $field);

                if ($this->matches($action->registry_key, $action->proposed_value, $readBack)) {
                    return $this->verified($action);
                }

                return $this->fail(
                    $action,
                    'reconciliation_required',
                    $exception instanceof BundleSocialException || $exception instanceof ProfileOptimizationException
                        ? $exception->getMessage()
                        : 'The provider outcome is unknown and requires reconciliation.',
                );
            }

            $readBackSnapshot = $this->profiles->refresh($action->location);
            $readBack = $this->payloads->fieldValue($readBackSnapshot, $field);

            if ($this->matches($action->registry_key, $action->proposed_value, $readBack)) {
                return $this->verified($action);
            }

            $action->forceFill([
                'status' => 'submitted_awaiting_google_review',
                'execution_status' => 'submitted_awaiting_google_review',
                'failure_code' => null,
                'failure_message' => null,
            ])->save();
            $this->event($action, 'profile_change_submitted');

            return $action->refresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * Run the deterministic execution contract without calling the real
     * provider. The caller supplies the simulated read-back value that the
     * provider would return after applying the change.
     */
    public function simulate(BusinessAction $action, mixed $simulatedReadBack): BusinessAction
    {
        $lock = Cache::lock('profile-change:'.$action->location_id, 120);

        if (! $lock->get()) {
            throw new ProfileOptimizationException('change_in_progress', 'Another profile change is already running.');
        }

        try {
            $action = DB::transaction(function () use ($action): BusinessAction {
                $locked = BusinessAction::query()
                    ->whereKey($action->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->authorizations->assertValid($locked);
                $this->validator->validateForExecution($locked);
                $this->changeValidator->validate($locked);

                return $locked;
            });
            $payload = $this->payloads->build($action);
            $matches = $this->matches($action->registry_key, $action->proposed_value, $simulatedReadBack);
            $action->forceFill([
                'status' => $matches ? 'applied_verified' : 'failed',
                'execution_status' => $matches ? 'applied_verified_simulated' : 'failed',
                'verified_at' => $matches ? now() : null,
                'failure_code' => $matches ? null : 'read_back_mismatch',
                'failure_message' => $matches ? null : 'The simulated read-back did not match the approved proposal.',
            ])->save();
            $this->event($action, $matches ? 'profile_change_verified_simulated' : 'profile_change_failed');

            return $action->refresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array{endpoint: string, payload: array<string, mixed>}  $request
     */
    private function send(BusinessAction $action, array $request): void
    {
        $teamId = (string) $action->location->bundle_team_id;

        match ($request['endpoint']) {
            'location' => $this->client->updateGoogleBusinessLocation($teamId, $request['payload']),
            'hours' => $this->client->updateGoogleBusinessHours(
                $teamId,
                (array) $request['payload']['fields'],
                (array) $request['payload']['hours'],
            ),
            'service_list' => $this->client->updateGoogleBusinessServiceList(
                $teamId,
                (array) $request['payload']['serviceItems'],
            ),
            'attributes' => $this->client->updateGoogleBusinessAttributes(
                $teamId,
                (array) $request['payload']['attributes'],
            ),
            default => throw new ProfileOptimizationException(
                'unsupported_endpoint',
                'The profile execution endpoint is not supported.',
            ),
        };
    }

    private function verified(BusinessAction $action): BusinessAction
    {
        $action->forceFill([
            'status' => 'applied_verified',
            'execution_status' => 'applied_verified',
            'verified_at' => now(),
            'failure_code' => null,
            'failure_message' => null,
        ])->save();
        $this->event($action, 'profile_change_verified');

        return $action->refresh();
    }

    private function fail(BusinessAction $action, string $code, string $message): BusinessAction
    {
        $action->forceFill([
            'status' => 'failed',
            'execution_status' => 'failed',
            'failure_code' => $code,
            'failure_message' => mb_substr($message, 0, 1000),
        ])->save();
        $this->event($action, 'profile_change_failed');

        return $action->refresh();
    }

    private function event(BusinessAction $action, string $event): void
    {
        BusinessManagerEvent::query()->create([
            'tenant_id' => $action->tenant_id,
            'location_id' => $action->location_id,
            'event' => $event,
            'subject_type' => $action->getMorphClass(),
            'subject_id' => $action->getKey(),
            'data' => [
                'field_key' => $action->field_key,
                'status' => $action->status,
            ],
        ]);
    }

    private function fieldFor(string $actionKey): string
    {
        return match ($actionKey) {
            'update_profile_description' => 'description',
            'update_primary_category' => 'primary_category',
            'update_service_list' => 'service_items',
            'update_regular_hours' => 'regular_hours',
            'update_primary_phone' => 'primary_phone',
            'update_website' => 'website',
            'update_verified_attribute' => 'attributes',
            default => throw new ProfileOptimizationException('unsupported_action', 'Unsupported profile action.'),
        };
    }

    private function matches(string $actionKey, mixed $proposed, mixed $actual): bool
    {
        return match ($actionKey) {
            'update_profile_description', 'update_website' => $this->normalizeText($proposed, $actual),
            'update_primary_phone' => preg_replace('/\D+/', '', (string) data_get($proposed, 'primaryPhone'))
                === preg_replace('/\D+/', '', (string) $actual),
            'update_primary_category' => data_get($proposed, 'name') === data_get($actual, 'name'),
            default => $this->changeValidator->currentValueHash($proposed)
                === $this->changeValidator->currentValueHash($actual),
        };
    }

    private function normalizeText(mixed $proposed, mixed $actual): bool
    {
        $expected = mb_strtolower(trim((string) (is_array($proposed)
            ? ($proposed['text'] ?? $proposed['uri'] ?? '')
            : $proposed)));
        $observed = mb_strtolower(trim((string) (is_array($actual)
            ? ($actual['text'] ?? $actual['uri'] ?? '')
            : $actual)));

        return $expected !== '' && $expected === $observed;
    }
}
