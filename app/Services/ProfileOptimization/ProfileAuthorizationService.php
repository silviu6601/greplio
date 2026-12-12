<?php

namespace App\Services\ProfileOptimization;

use App\Jobs\ExecuteApprovedProfileChange;
use App\Models\BusinessAction;
use App\Models\BusinessRequest;
use App\Models\BusinessRequestRecipient;
use App\Models\User;
use App\Services\LocationAccessService;
use Illuminate\Support\Facades\Cache;

class ProfileAuthorizationService
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly GoogleProfileReadService $profiles,
        private readonly ProfileChangePayloadBuilder $payloads,
        private readonly ProfileChangeValidator $validator,
        private readonly ProfileExecutionAuthorizationService $authorizations,
    ) {}

    /**
     * @param  array<string, mixed>  $fields
     */
    public function handle(BusinessRequest $request, BusinessRequestRecipient $recipient, array $fields): void
    {
        $action = BusinessAction::query()
            ->whereKey($request->business_action_id)
            ->first();

        if (! $action instanceof BusinessAction) {
            return;
        }

        if ((string) ($fields['decision'] ?? '') === 'approve') {
            $expected = (string) data_get($request->requested_information, 'proposal_fingerprint', '');
            $actual = $this->validator->reviewFingerprint($action);

            if ($expected === '' || ! hash_equals($expected, $actual)) {
                throw new ProfileOptimizationException(
                    'stale_displayed_proposal',
                    'This proposal changed after the review was prepared. Please request a fresh approval.',
                );
            }
        }

        $this->authorizeAction(
            $action,
            $recipient->user,
            (string) ($fields['decision'] ?? ''),
            filled($fields['comment'] ?? null) ? (string) $fields['comment'] : null,
        );
    }

    public function authorizeAction(
        BusinessAction $action,
        ?User $user,
        string $decision,
        ?string $comment = null,
    ): void {
        $lock = Cache::lock('profile-change:'.$action->location_id, 120);

        if (! $lock->block(5)) {
            throw new ProfileOptimizationException(
                'change_in_progress',
                'The profile proposal is being updated by another request.',
            );
        }

        try {
            $action->refresh();

            if (in_array($action->status, ['approved', 'applying', 'applied_verified', 'submitted_awaiting_google_review'], true)) {
                return;
            }

            if ($user === null || ! $this->access->canManage($user, $action->location)) {
                $action->forceFill([
                    'status' => 'needs_confirmation',
                    'failure_code' => 'authorization_revoked',
                    'failure_message' => 'The approving user no longer has permission to manage this location.',
                ])->save();

                return;
            }

            if ($decision !== 'approve') {
                $action->forceFill([
                    'status' => 'needs_confirmation',
                    'failure_code' => null,
                    'failure_message' => mb_substr((string) ($comment ?? 'The customer requested changes.'), 0, 1000),
                ])->save();

                return;
            }

            try {
                $fresh = $this->profiles->refresh($action->location);
                $field = $this->fieldFor($action->registry_key);
                $currentValue = $this->payloads->fieldValue($fresh, $field);
            } catch (ProfileOptimizationException $exception) {
                $action->forceFill([
                    'status' => 'needs_confirmation',
                    'failure_code' => 'current_value_unavailable',
                    'failure_message' => $exception->getMessage(),
                ])->save();

                return;
            }

            if (! hash_equals(
                (string) $action->current_value_hash,
                $this->validator->currentValueHash($currentValue),
            )) {
                $action->forceFill([
                    'status' => 'needs_confirmation',
                    'failure_code' => 'stale_proposal',
                    'failure_message' => 'The current Google value changed after this proposal was prepared.',
                ])->save();

                return;
            }

            $this->authorizations->approve($action, $user);
            $action->forceFill([
                'status' => 'approved',
                'execution_status' => 'approved',
                'failure_code' => null,
                'failure_message' => null,
            ])->save();
        } finally {
            $lock->release();
        }

        // The exact approval is the authorization. Writes stay off unless enabled,
        // and the job is dispatched only after the lock above is released.
        if ($action->status === 'approved' && config('services.profile_optimization.public_write_enabled', false)) {
            ExecuteApprovedProfileChange::dispatch($action->getKey())->afterCommit();
        }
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
}
