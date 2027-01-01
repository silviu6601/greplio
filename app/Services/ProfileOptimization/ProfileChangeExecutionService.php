<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\BusinessManagerEvent;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\BusinessManager\BusinessActionValidator;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProfileChangeExecutionService
{
    public function __construct(
        private readonly BusinessActionValidator $validator,
        private readonly ProfileChangeValidator $changeValidator,
        private readonly ProfileChangePayloadBuilder $payloads,
        private readonly GoogleProfileReadService $profiles,
        private readonly BusinessContextService $context,
        private readonly BundleSocialClient $client,
        private readonly ProfileExecutionAuthorizationService $authorizations,
        private readonly SimulatedExecutionGuard $simulationGuard,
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
            $field = $this->payloads->fieldFor($action->registry_key);
            $currentValue = $this->payloads->currentFor($action->registry_key, $action->proposed_value, $current);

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

            $sent = [];

            try {
                $sent = $this->send($action, $request);
            } catch (Throwable $exception) {
                $reconciled = $this->profiles->refresh($action->location);
                $readBack = $this->payloads->fieldValue($reconciled, $field);

                if ($this->confirmed($action, $reconciled, $field, $sent)) {
                    return $this->verified($action, $reconciled);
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
            if ($this->confirmed($action, $readBackSnapshot, $field, $sent)) {
                return $this->verified($action, $readBackSnapshot);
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
     * A submitted change counts as applied only once a later read of the
     * authorized profile shows it.
     */
    public function reconcile(Location $location, ProfileSnapshot $snapshot): void
    {
        $pending = $location->businessActions()->where('status', 'submitted_awaiting_google_review')
            ->where('registry_key', '!=', 'publish_business_photo')->get();

        foreach ($pending as $action) {
            if ($action->executed_at !== null && $snapshot->captured_at?->gte($action->executed_at)
                && $this->confirmed($action, $snapshot, $this->payloads->fieldFor($action->registry_key), [])) {
                $this->verified($action, $snapshot);
            }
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
     * Complete controlled simulated execution for an isolated QA profile.
     *
     * This follows the same contract as a real execution: authorization and
     * opportunity currency are revalidated, the latest simulated provider
     * state is re-read and compared with the approved fingerprint, and the
     * result is marked verified only after the simulated read-back matches.
     * It never contacts the live provider and never mutates a real record.
     */
    public function executeSimulated(BusinessAction $action): BusinessAction
    {
        if ($action->execution_status === 'applied_verified_simulated') {
            return $action;
        }

        if (! $this->simulationGuard->isDevelopmentDeployment()) {
            throw new ProfileOptimizationException(
                'simulation_not_available',
                'Simulated execution is only available in a development deployment.',
            );
        }

        if (! $this->simulationGuard->isIsolatedSimulation($action->location)) {
            throw new ProfileOptimizationException(
                'simulation_scope_error',
                'This is not an isolated QA simulation, so it cannot be executed in simulation.',
            );
        }

        $snapshot = $action->location->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')
            ->latest('id')
            ->first();

        if ($snapshot === null) {
            throw new ProfileOptimizationException(
                'simulation_snapshot_missing',
                'The simulated profile has no readable snapshot.',
            );
        }

        $current = $this->payloads->currentFor($action->registry_key, $action->proposed_value, $snapshot);

        if (! hash_equals(
            (string) $action->current_value_hash,
            $this->changeValidator->currentValueHash($current),
        )) {
            return $this->fail($action, 'stale_proposal', 'The simulated provider state changed after approval.');
        }

        return $this->simulate($action, $this->simulatedReadBack($action));
    }

    private function simulatedReadBack(BusinessAction $action): mixed
    {
        return match ($action->registry_key) {
            'update_service_list' => data_get($action->proposed_value, 'serviceItems', []),
            default => $action->proposed_value,
        };
    }

    /**
     * A published photo is recognised by the name the provider returned for it.
     *
     * @param  array<string, mixed>  $sent
     */
    private function confirmed(BusinessAction $action, ProfileSnapshot $snapshot, string $field, array $sent): bool
    {
        if ($action->registry_key === 'publish_business_photo') {
            $name = (string) ($sent['name'] ?? '');

            return $name !== '' && in_array($name, array_column((array) data_get($snapshot->normalized, 'media_items', []), 'name'), true);
        }

        return $this->matches($action->registry_key, $action->proposed_value, $this->payloads->fieldValue($snapshot, $field));
    }

    /**
     * @param  array{endpoint: string, payload: array<string, mixed>}  $request
     * @return array<string, mixed>
     */
    private function send(BusinessAction $action, array $request): array
    {
        $teamId = (string) $action->location->bundle_team_id;

        // Categories and addresses are checked by Google before anything is changed.
        if (isset($request['payload']['categories']) || isset($request['payload']['storefrontAddress'])) {
            $this->client->updateGoogleBusinessLocation($teamId, $request['payload'], validateOnly: true);
        }

        return match ($request['endpoint']) {
            'place_action' => $this->client->createGoogleBusinessPlaceActionLink($teamId, $request['payload']['uri'], $request['payload']['placeActionType']),
            'media' => $this->publishPhoto($teamId, $request['payload']),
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

    /**
     * @param  array<string, mixed>  $photo
     * @return array<string, mixed>
     */
    private function publishPhoto(string $teamId, array $photo): array
    {
        $contents = Storage::disk('local')->get($photo['path']);

        if ($contents === null) {
            throw new ProfileOptimizationException('photo_missing', 'The approved photo is no longer available. Please upload it again.');
        }

        $upload = $this->client->uploadFile($teamId, $contents, basename($photo['path']));

        return $this->client->createGoogleBusinessMedia($teamId, (string) ($upload['id'] ?? ''), $photo['category'], $photo['description']);
    }

    private function verified(BusinessAction $action, ?ProfileSnapshot $snapshot = null): BusinessAction
    {
        $action->forceFill([
            'status' => 'applied_verified',
            // Anything but the production provider is a stand-in, never a live Google change.
            'execution_status' => parse_url((string) config('services.bundle_social.base_url'), PHP_URL_HOST) === 'api.bundle.social'
                ? 'applied_verified'
                : 'applied_verified_simulated',
            'verified_at' => now(),
            'failure_code' => null,
            'failure_message' => null,
        ])->save();
        $this->event($action, 'profile_change_verified');
        if ($snapshot !== null) {
            $this->refreshVerifiedFacts($action, $snapshot);
        }
        $this->completeOpportunity($action);

        return $action->refresh();
    }

    /**
     * A verified read-back is the provider evidence that the Business Twin fact
     * is now current, so the twin is refreshed from the observation that proved
     * the change instead of waiting for the next scheduled collection.
     */
    private function refreshVerifiedFacts(BusinessAction $action, ProfileSnapshot $snapshot): void
    {
        $key = $this->factKey($action->registry_key);
        if ($key === null) {
            return;
        }

        $field = $this->payloads->fieldFor($action->registry_key);
        $observed = $this->payloads->fieldValue($snapshot, $field);
        $this->context->putFact(
            $action->location,
            $key,
            ['value' => $observed],
            'profile',
            BusinessFact::VERIFIED_PROVIDER,
            'google_profile_read_back:'.$action->uuid,
            'Verified on Google after a profile change',
            now(),
            verifiedAt: now(),
            freshUntil: now()->addDays(30),
        );
    }

    private function completeOpportunity(BusinessAction $action): void
    {
        $opportunity = $action->growthOpportunity()->first();
        if ($opportunity instanceof GrowthOpportunity && $opportunity->isActive()) {
            $opportunity->forceFill([
                'lifecycle_state' => 'completed',
                'superseded_at' => now(),
            ])->save();
        }
    }

    private function factKey(string $registryKey): ?string
    {
        return match ($registryKey) {
            'update_profile_description' => 'business_description',
            'update_service_list' => 'services',
            'update_primary_category' => 'primary_category',
            'update_additional_categories' => 'additional_categories',
            'update_primary_phone' => 'primary_phone',
            'update_website' => 'website',
            'update_regular_hours' => 'opening_hours',
            'update_special_hours' => 'special_hours',
            'update_address' => 'address_change',
            'update_place_action_link' => 'action_link',
            'publish_business_photo' => 'business_photo',
            default => null,
        };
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

    private function matches(string $actionKey, mixed $proposed, mixed $actual): bool
    {
        return match ($actionKey) {
            'update_profile_description', 'update_website' => $this->normalizeText($proposed, $actual),
            'update_address' => mb_strtolower(implode('|', app(ProfileValueFormatter::class)->lines('address', $proposed)))
                === mb_strtolower(implode('|', app(ProfileValueFormatter::class)->lines('address', $actual))),
            'update_primary_phone' => preg_replace('/\D+/', '', (string) data_get($proposed, 'primaryPhone'))
                === preg_replace('/\D+/', '', (string) $actual),
            'update_primary_category' => data_get($proposed, 'name') === data_get($actual, 'name'),
            'update_service_list' => $this->changeValidator->currentValueHash(data_get($proposed, 'serviceItems'))
                === $this->changeValidator->currentValueHash($actual),
            'update_verified_attribute' => collect((array) $actual)->contains(fn (mixed $attribute): bool => data_get($attribute, 'name') === data_get($proposed, 'name')
                && data_get($attribute, 'values') === data_get($proposed, 'values')),
            'update_additional_categories' => collect((array) $actual)->pluck('name')->sort()->values()->all()
                === collect((array) data_get($proposed, 'additionalCategories'))->pluck('name')->sort()->values()->all(),
            'update_place_action_link' => collect((array) $actual)->contains(fn (mixed $link): bool => data_get($link, 'uri') === data_get($proposed, 'uri')
                && data_get($link, 'placeActionType') === data_get($proposed, 'placeActionType')),
            'update_special_hours' => $this->specialDates((array) data_get($proposed, 'specialHourPeriods'))
                === $this->specialDates((array) data_get($actual, 'specialHourPeriods')),
            default => $this->changeValidator->currentValueHash($proposed)
                === $this->changeValidator->currentValueHash($actual),
        };
    }

    /**
     * Google may return times as text or as hour and minute objects.
     *
     * @param  array<int, mixed>  $periods
     * @return array<int, string>
     */
    private function specialDates(array $periods): array
    {
        $time = fn (mixed $value): string => is_array($value)
            ? sprintf('%02d:%02d', $value['hours'] ?? 0, $value['minutes'] ?? 0)
            : substr((string) $value, 0, 5);

        return collect($periods)
            ->map(fn (mixed $period): string => sprintf('%04d-%02d-%02d', data_get($period, 'startDate.year'), data_get($period, 'startDate.month'), data_get($period, 'startDate.day'))
                .(data_get($period, 'closed') ? ' closed' : ' '.$time(data_get($period, 'openTime')).'-'.$time(data_get($period, 'closeTime'))))
            ->sort()
            ->values()
            ->all();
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
