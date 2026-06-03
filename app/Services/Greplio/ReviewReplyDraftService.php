<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewReplyGenerators\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplyGenerators\ReviewReplyGeneratorResolver;
use Illuminate\Auth\Access\AuthorizationException;

class ReviewReplyDraftService
{
    public function __construct(
        private BrandVoiceSettingsService $brandVoiceSettingsService,
        private ReviewReplyGeneratorResolver $reviewReplyGeneratorResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function createDraftForReview(Review $review, array $options = []): ?ReviewReplyDraft
    {
        if ($review->is_answered || filled($review->owner_reply_text)) {
            return null;
        }

        $status = $review->is_risky
            ? ReviewReplyDraftStatus::NEEDS_APPROVAL
            : ReviewReplyDraftStatus::DRAFT;
        $generationContext = $this->generationContext($options);
        $generator = $this->reviewReplyGeneratorResolver->resolve();

        $draft = ReviewReplyDraft::query()->firstOrCreate([
            'tenant_id' => $review->tenant_id,
            'review_id' => $review->id,
        ], [
            'location_id' => $review->location_id,
            'status' => $status,
            'draft_text' => $this->generateDraftText($review, $generationContext, $generator),
            'generator_slug' => $generator->generatorSlug(),
            'metadata' => [
                'brand_voice' => $generationContext['brand_voice'],
                'generator_context' => $generationContext,
                'is_risky' => $review->is_risky,
            ],
        ]);

        if ($draft->wasRecentlyCreated || ! $review->is_risky || $draft->status === ReviewReplyDraftStatus::NEEDS_APPROVAL) {
            return $draft;
        }

        $draft->update([
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'metadata' => array_merge($draft->metadata ?? [], [
                'is_risky' => true,
                'risk_reapproval_required_at' => now()->toISOString(),
            ]),
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function approve(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::APPROVED,
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function reject(ReviewReplyDraft $draft, User $user, Tenant $tenant, ?string $reason = null): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::REJECTED,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function resetRejectedToDraft(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        if ($draft->status !== ReviewReplyDraftStatus::REJECTED) {
            return $draft->refresh();
        }

        $draft->update([
            'status' => ReviewReplyDraftStatus::DRAFT,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markNeedsApproval(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'approved_by_user_id' => null,
            'approved_at' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeDraftForTenant(ReviewReplyDraft $draft, User $user, Tenant $tenant): void
    {
        $draft->loadMissing('review');

        if (
            $draft->tenant_id !== $tenant->id
            || $draft->location_id !== $draft->review->location_id
            || $draft->tenant_id !== $draft->review->tenant_id
            || ! $user->canAccessTenant($tenant)
        ) {
            throw new AuthorizationException('You are not authorized to manage this review reply draft.');
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function generateDraftText(Review $review, array $generationContext, ReviewReplyGeneratorInterface $generator): string
    {
        return $generator->generate($review, $generationContext);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function generationContext(array $options): array
    {
        $brandVoice = $options['brand_voice'] ?? $options['brand_voice_summary'] ?? null;
        $forbiddenPhrases = array_values(array_filter($options['forbidden_phrases'] ?? []));

        if (! filled($brandVoice)) {
            $tenant = $options['tenant'] ?? null;

            if ($tenant instanceof Tenant) {
                $setting = $this->brandVoiceSettingsService->settingForTenant($tenant);

                $brandVoice = $setting?->summary();
                $forbiddenPhrases = array_values(array_filter(array_merge(
                    $forbiddenPhrases,
                    $setting?->forbidden_phrases ?? [],
                )));
            }
        }

        return [
            'brand_voice' => filled($brandVoice) ? (string) $brandVoice : null,
            'forbidden_phrases' => $forbiddenPhrases,
            'safety_rules' => [
                'never include private customer, patient, or client details',
                'never promise refunds',
                'never say "we guarantee"',
            ],
        ];
    }
}
