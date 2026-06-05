<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;

class RuleBasedReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    public function providerSlug(): string
    {
        return 'rule_based_v1';
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        $topic = $this->humanizedFirst($input->topics);
        $complaint = $this->humanizedFirst($input->complaintCategories);
        $praise = $this->humanizedFirst($input->praiseCategories);

        $draft = match ($input->replyStrategy) {
            'deescalate_risk' => 'Thank you for bringing this to our attention. We are sorry to hear about your experience. We would like the right team to review this carefully and follow up through the appropriate channel.',
            'address_complaint' => 'Thank you for sharing your feedback. We are sorry the '.($complaint ?: $topic ?: 'experience').' affected your visit. We will share this with the local team so they can keep improving the experience.',
            'thank_positive' => 'Thank you for the kind review. We are glad you enjoyed the '.($praise ?: $topic ?: 'experience').', and we appreciate you taking the time to share your experience.',
            'invite_follow_up' => 'Thank you for taking the time to share your feedback. We appreciate hearing about your experience and will share it with the local team.',
            'acknowledge_owner_replied' => 'Thank you again for sharing your feedback. Our team has already responded and appreciates the opportunity to follow up.',
            default => 'Thank you for taking the time to share your feedback. We appreciate hearing about your experience.',
        };

        return new ReviewReplyGenerationResult(
            draftText: $draft,
            provider: $this->providerSlug(),
            model: null,
            promptVersion: 'rule_based_v1',
            safetyFlags: ['deterministic_template'],
            metadata: [
                'template_strategy' => $input->replyStrategy,
            ],
        );
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function humanizedFirst(array $values): ?string
    {
        $value = collect($values)->first(fn (mixed $item): bool => filled($item));

        return filled($value) ? str((string) $value)->replace('_', ' ')->lower()->toString() : null;
    }
}
