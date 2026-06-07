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
        $highlight = $this->humanizedFirst($this->highlightTopics($input->reviewHighlights));
        $safeTopic = $praise ?: $complaint ?: $topic ?: $highlight;
        $businessName = $this->safeBusinessName($input->businessName ?? $input->locationName);

        $draft = match ($input->replyStrategy) {
            'deescalate_risk' => 'Thank you for bringing this to our attention. We are sorry to hear about your experience. We would like the right team to review this carefully and follow up through the appropriate channel.',
            'address_complaint' => $this->negativeDraft($safeTopic, $businessName),
            'thank_positive' => $this->positiveDraft($safeTopic, $businessName),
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

    /**
     * @param  array<int, mixed>  $highlights
     * @return array<int, string>
     */
    private function highlightTopics(array $highlights): array
    {
        $topics = [];

        foreach ($highlights as $highlight) {
            if (! is_array($highlight)) {
                continue;
            }

            foreach (['feature', 'topic', 'category'] as $key) {
                if (filled($highlight[$key] ?? null)) {
                    $topics[] = (string) $highlight[$key];
                }
            }
        }

        return $topics;
    }

    private function positiveDraft(?string $topic, ?string $businessName): string
    {
        $enjoyedPhrase = $this->positiveEnjoyedPhrase($topic);

        if ($topic !== null && $businessName !== null) {
            return "Thank you for the kind review. We're glad you enjoyed {$enjoyedPhrase} at {$businessName}, and we appreciate you sharing your experience.";
        }

        if ($businessName !== null) {
            return "Thank you for the kind review. We're glad you enjoyed your visit to {$businessName}, and we appreciate you taking the time to share it.";
        }

        if ($topic !== null) {
            return "Thank you for the kind review. We're glad you enjoyed {$enjoyedPhrase}, and we appreciate you sharing your experience.";
        }

        return "Thank you for the kind review. We're glad you enjoyed your visit, and we appreciate you taking the time to share it.";
    }

    private function negativeDraft(?string $topic, ?string $businessName): string
    {
        if ($topic !== null && $businessName !== null) {
            return "Thank you for sharing your feedback. We are sorry {$topic} affected your visit to {$businessName}. We will share this with the local team so they can keep improving the experience.";
        }

        if ($topic !== null) {
            return "Thank you for sharing your feedback. We are sorry {$topic} affected your visit. We will share this with the local team so they can keep improving the experience.";
        }

        return 'Thank you for sharing your feedback. We are sorry the experience affected your visit. We will share this with the local team so they can keep improving the experience.';
    }

    private function positiveEnjoyedPhrase(?string $topic): string
    {
        if ($topic === null || in_array($topic, ['service', 'atmosphere'], true)) {
            return 'your experience';
        }

        return 'the '.$topic;
    }

    private function safeBusinessName(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $name = str((string) $value)
            ->replaceMatches('/https?:\/\/\S+/i', '')
            ->replaceMatches('/[^A-Za-z0-9& .,\'-]/', ' ')
            ->squish()
            ->limit(60, '')
            ->toString();

        return filled($name) ? $name : null;
    }
}
