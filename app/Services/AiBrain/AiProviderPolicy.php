<?php

namespace App\Services\AiBrain;

use App\Models\AiActivationEvent;
use App\Models\AiBrainPrompt;
use App\Models\User;
use LogicException;

/**
 * The owner's permanent routing rule (AI-ROUTING-01, 30 December 2026). Every text operation runs on the
 * standard model. Anything else needs the designated owner's recorded approval of that exact version.
 * The values are constants on purpose: no environment variable, stored setting or seeder can change them.
 */
class AiProviderPolicy
{
    public const VERSION = 'AI-ROUTING-01';

    public const PROVIDER = 'deepseek';

    public const MODEL = 'deepseek-flash';

    public const BASE_URL = 'https://api.deepseek.com';

    /** The activation event that records the owner's approval of one alternative route. */
    public const ROUTE_APPROVAL = 'owner_route_approval';

    public function isStandard(?string $provider, ?string $model): bool
    {
        return $provider === self::PROVIDER && $model === self::MODEL;
    }

    public function isOwner(?User $user): bool
    {
        return $user !== null && $user->isAdmin()
            && mb_strtolower((string) $user->email) === mb_strtolower((string) config('services.ai_brain.owner_email'));
    }

    public function assertOwner(?User $user): void
    {
        if (! $this->isOwner($user)) {
            throw new LogicException('Only the designated owner can approve or change which AI configuration runs.');
        }
    }

    public function allows(?string $provider, ?string $model, ?AiBrainPrompt $prompt = null): bool
    {
        return $this->isStandard($provider, $model) || $this->hasRouteApproval($prompt, $provider, $model);
    }

    /** An approval covers one version's exact content and one provider and model. */
    public function hasRouteApproval(?AiBrainPrompt $prompt, ?string $provider, ?string $model): bool
    {
        if ($prompt === null || ! $prompt->exists) {
            return false;
        }

        return AiActivationEvent::query()->where('action', self::ROUTE_APPROVAL)->where('ai_brain_prompt_id', $prompt->getKey())->with('actor')->get()
            ->contains(function (AiActivationEvent $event) use ($prompt, $provider, $model): bool {
                $record = (array) json_decode((string) $event->notes, true);

                return $this->isOwner($event->actor)
                    && data_get($record, 'proposed.provider') === $provider
                    && data_get($record, 'proposed.model') === $model
                    && data_get($record, 'proposed.checksum') === $prompt->checksum;
            });
    }
}
