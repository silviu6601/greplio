<?php

namespace App\Services\ReviewManager;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\AiExecution;
use App\Models\BusinessReview;
use App\Models\Location;
use App\Models\User;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\Prospects\ReviewPolicyGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

class ReviewReplyService
{
    private const REVIEW_CHARACTERS = 2000;

    public function __construct(
        private readonly LocationAccessService $access,
        private readonly ProfileOpportunityService $opportunities,
        private readonly SensitiveReviewGuard $sensitivity,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly PromptRegistryService $prompts,
        private readonly BusinessIntelligenceContext $intelligence,
    ) {}

    public function draft(BusinessReview $review, User $user): BusinessReview
    {
        $this->authorize($review->location, $user);

        return $this->prepare($review);
    }

    /** Background preparation: saves a draft for the owner to approve. It never publishes. */
    public function draftUnanswered(BusinessReview $review): BusinessReview
    {
        // Only untouched reviews: an owner's own draft, rejection or deferral is never replaced.
        if ($review->reply_status !== 'unanswered' || filled($review->suggested_reply)) {
            return $review;
        }

        return $this->prepare($review);
    }

    private function prepare(BusinessReview $review): BusinessReview
    {
        if (filled($review->owner_reply)) {
            $review->forceFill(['reply_status' => 'answered'])->save();

            return $review;
        }

        if (! in_array($review->reply_status, ['unanswered', 'requires_information', 'rejected', 'deferred'], true)) {
            return $review;
        }

        $classification = $this->sensitivity->classify($review->text);
        $location = $review->location;
        $business = $this->businessContext($location);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->first();
        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'review_reply_generation') : null;

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            throw new AiBrainException('prompt_missing', 'Review reply drafting is not configured.');
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? $location->name),
            'rating' => $review->rating !== null ? (string) $review->rating : '',
            'review' => mb_substr((string) $review->text, 0, self::REVIEW_CHARACTERS),
            // The review decides the language; the business's country only matters when there are no words.
            'language' => filled($review->text) ? 'the same language as the review text' : (string) ($business['language'] ?? 'American English'),
            'knowledge' => trim(($business['category'] === '' ? '' : 'Business category: '.$business['category'].'. ').($business['services'] === '' ? '' : 'Services this business offers: '.$business['services'].'.')),
        ], $classification['level'] !== 'routine' ? ['sensitive' => '1'] : []);
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $reservation = null;

        try {
            $reservation = $this->budgets->reserveOperation(
                $feature,
                'review_reply_draft',
                $provider,
                is_string($model) ? $model : null,
                2000,
                projectedInputTokens: 1000,
                operationCap: 0.01,
            );
            $result = $this->router->run($provider, is_string($model) ? $model : null, [
                'instructions' => $parts['system'],
                'prompt' => $parts['user'],
            ], [
                'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['reply'], 'properties' => ['reply' => ['type' => 'string']]],
                'schema_name' => 'review_reply_draft',
                // The model reasons before it writes; a small limit returned nothing.
                'max_output_tokens' => $task->tokens(2000),
                'reasoning_effort' => $task->effort('low'),
                'timeout' => 90,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            throw $exception;
        }

        $reply = trim((string) ($result->structured['reply'] ?? ''));

        if ($reply === '' || mb_strlen($reply) > 700 || ReviewPolicyGuard::violates($reply) || preg_match('/https?:|www\.|[\w.+-]+@[\w-]+\.\w+/i', $reply)
            || $this->namesDeclinedWork($location, $reply)) {
            $this->record($feature, $prompt, $location, $review, $result, $reservation, 'failed');

            throw new \LogicException('The generated reply was unsafe or too long.');
        }

        $review->forceFill([
            'suggested_reply' => $reply,
            'suggested_reply_language' => $this->sensitivity->language($reply),
            'suggested_reply_hash' => hash('sha256', $reply),
            'reply_status' => 'awaiting_approval',
            'attention_required' => $classification['attention_required'],
            'sensitivity' => $classification['level'],
            'approved_reply' => null,
            'approved_reply_hash' => null,
            'approved_by' => null,
            'approved_at' => null,
            'evidence' => [
                ...(array) $review->evidence,
                'model' => $result->model,
                'prompt_version' => $prompt->version,
                'effective_prompt' => implode("\n\n", $parts),
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'cost_usd' => $result->estimatedCost,
                'sensitivity' => $classification,
            ],
        ])->save();
        $this->record($feature, $prompt, $location, $review, $result, $reservation, 'success');

        return $review;
    }

    /** Which model and prompt wrote each draft, without the customer's words. */
    private function record(AiBrainFeature $feature, AiBrainPrompt $prompt, Location $location, BusinessReview $review, AiProviderResult $result, ?AiCostReservation $reservation, string $status): void
    {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(), 'ai_brain_prompt_id' => $prompt->getKey(), 'ai_cost_reservation_id' => $reservation?->getKey(),
            'operation' => 'review_reply_draft', 'provider' => $result->provider, 'model' => $result->model, 'status' => $status,
            'input_summary' => ['location_id' => $location->getKey(), 'review' => $review->getKey(), 'prompt_version' => $prompt->version, 'context_version' => BusinessIntelligenceContext::VERSION],
            'duration_ms' => $result->durationMs, 'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost, 'cost_basis' => $reservation?->cost_basis ?? 'unavailable',
            'error_category' => $status === 'failed' ? 'unsafe_reply' : null,
        ]);
    }

    public function edit(BusinessReview $review, User $user, string $reply): BusinessReview
    {
        $this->authorize($review->location, $user);

        if (filled($review->owner_reply)) {
            throw new \LogicException('This review already has a published owner reply. Greplio will preserve it.');
        }

        $reply = trim($reply);

        if ($reply === '' || mb_strlen($reply) > 700 || ReviewPolicyGuard::violates($reply)) {
            throw new \InvalidArgumentException('The reply is empty, too long or contains unsupported wording.');
        }

        $review->forceFill([
            'suggested_reply' => $reply,
            'suggested_reply_language' => $this->sensitivity->language($reply),
            'suggested_reply_hash' => hash('sha256', $reply),
            'reply_status' => 'awaiting_approval',
            'approved_reply' => null,
            'approved_reply_hash' => null,
            'approved_by' => null,
            'approved_at' => null,
            // The owner's own words are never replaced by a new draft.
            'evidence' => [...(array) $review->evidence, 'owner_edited' => true],
        ])->save();

        return $review;
    }

    public function approve(BusinessReview $review, User $user): BusinessReview
    {
        $this->authorize($review->location, $user);

        if ($review->reply_status !== 'awaiting_approval' || ! filled($review->suggested_reply)) {
            throw new \LogicException('This review has no reply waiting for approval.');
        }

        // A draft written before the owner said no is checked again; the owner's own wording is theirs.
        if (! data_get($review->evidence, 'owner_edited') && $this->namesDeclinedWork($review->location, (string) $review->suggested_reply)) {
            throw new \LogicException('This draft names a service you told me you do not offer. Edit it or ask for a new one.');
        }

        $review->forceFill([
            'reply_status' => 'approved',
            'approved_reply' => $review->suggested_reply,
            'approved_reply_hash' => hash('sha256', (string) $review->suggested_reply),
            'approved_by' => $user->getKey(),
            'approved_at' => now(),
        ])->save();

        return $review;
    }

    public function reject(BusinessReview $review, User $user): BusinessReview
    {
        $this->authorize($review->location, $user);
        $review->forceFill(['reply_status' => 'rejected', 'approved_reply' => null, 'approved_reply_hash' => null, 'approved_by' => null, 'approved_at' => null])->save();

        return $review;
    }

    public function defer(BusinessReview $review, User $user): BusinessReview
    {
        $this->authorize($review->location, $user);
        $review->forceFill(['reply_status' => 'deferred'])->save();

        return $review;
    }

    public function markManual(BusinessReview $review, User $user): BusinessReview
    {
        $this->authorize($review->location, $user);
        $review->forceFill(['reply_status' => 'manual_handling', 'attention_required' => true])->save();

        return $review;
    }

    /**
     * Prepare authorized provider execution. Real external mutations remain
     * disabled unless the shared profile write switch is explicitly enabled.
     *
     * @return array<string, mixed>
     */
    public function submit(BusinessReview $review, User $user): array
    {
        $this->authorize($review->location, $user);

        if ($review->reply_status !== 'approved' || ! filled($review->approved_reply)) {
            throw new \LogicException('Only an approved reply can be submitted.');
        }

        if (! hash_equals((string) $review->approved_reply_hash, hash('sha256', (string) $review->approved_reply))) {
            throw new \LogicException('The approved reply changed after approval. Please approve it again.');
        }

        if (filled($review->owner_reply) && (string) $review->owner_reply !== (string) $review->approved_reply) {
            throw new \LogicException('A different owner reply already exists on Google. Greplio will not overwrite it.');
        }

        $payload = [
            'teamId' => $review->location->bundle_team_id,
            'reviewId' => $review->provider_review_id ?: $review->external_review_id,
            'reply' => $review->approved_reply,
        ];

        if (! config('services.profile_optimization.public_write_enabled', false)) {
            return [
                'external_publishing_supported' => true,
                'external_publishing_disabled' => true,
                'reason' => 'Real review reply submission is disabled until an authorized destination is explicitly approved.',
                'prepared_payload' => $payload,
                'verification_status' => 'unverified',
            ];
        }

        $response = app(BundleSocialClient::class)
            ->updateGoogleReviewReply((string) $payload['teamId'], (string) $payload['reviewId'], (string) $payload['reply']);
        $review->forceFill([
            'reply_status' => 'submitted',
            'submitted_at' => now(),
            'provider_request_id' => (string) data_get($response, 'id', ''),
        ])->save();

        return [
            'external_publishing_supported' => true,
            'external_publishing_disabled' => false,
            'provider_response' => $response,
            'verification_status' => 'pending_provider_readback',
        ];
    }

    /** A public reply never repeats work the owner said they do not do, even when the review names it. */
    private function namesDeclinedWork(Location $location, string $reply): bool
    {
        return $this->intelligence->mentionsAny($reply, $this->intelligence->declinedServices($location));
    }

    /**
     * @return array<string, mixed>
     */
    private function businessContext(Location $location): array
    {
        $snapshot = $this->opportunities->snapshot($location);
        // Only services the business really offers; a category suggestion must not reach a public reply.
        $services = implode(', ', array_slice($this->intelligence->offeredServices($location), 0, 20));

        return [
            'business_name' => (string) ($snapshot?->normalized['business_name'] ?? $location->name),
            'category' => (string) data_get($snapshot?->normalized, 'primary_category.displayName', ''),
            'services' => $services,
            'language' => data_get($snapshot?->normalized, 'address.regionCode') === 'RO' ? 'Romanian' : 'American English',
        ];
    }

    private function authorize(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }
}
