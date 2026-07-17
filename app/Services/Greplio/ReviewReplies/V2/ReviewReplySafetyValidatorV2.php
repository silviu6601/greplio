<?php

namespace App\Services\Greplio\ReviewReplies\V2;

use Illuminate\Support\Str;

class ReviewReplySafetyValidatorV2
{
    /**
     * Validate a generated reply against v2 safety rules.
     *
     * @param  array<int, string>  $broadIssueCategories
     * @return array{passed: bool, violations: array<int, string>, warnings: array<int, string>}
     */
    public function validate(string $replyText, ReviewReplyStrategyV2 $strategy, string $reviewText): array
    {
        $violations = [];
        $warnings = [];

        // Check for negative-detail amplification in negative/mixed replies
        if ($strategy->isNegative || $strategy->isMixed) {
            $detailAmplification = $this->checkNegativeDetailAmplification($replyText, $strategy->broadIssueCategories);
            if ($detailAmplification !== null) {
                $violations[] = $detailAmplification;
            }
        }

        // Check for apology in negative reviews
        if ($strategy->isNegative && ! $strategy->isRatingOnly) {
            if (! $this->containsApology($replyText)) {
                $violations[] = 'negative_reply_lacks_apology';
            }
        }

        // Check for accountability language in negative reviews
        if ($strategy->intent === ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION) {
            if (! $this->containsAccountability($replyText)) {
                $violations[] = 'negative_reply_lacks_accountability';
            }
        }

        // Check for offline follow-up in negative reviews
        if ($strategy->isNegative) {
            if (! $this->containsOfflineFollowUp($replyText)) {
                $violations[] = 'negative_reply_lacks_offline_follow_up';
            }
        }

        // Check for defensive language
        if ($this->containsDefensiveLanguage($replyText)) {
            $violations[] = 'reply_sounds_defensive';
        }

        // Check for third-party names in the reply (when flagged)
        if ($strategy->hasThirdPartyOrViral) {
            if ($this->containsNamedEntityRepeats($replyText, $reviewText)) {
                $violations[] = 'third_party_names_repeated';
            }
        }

        // Check for invented details in rating-only replies
        if ($strategy->isRatingOnly) {
            if ($this->containsInventedDetails($replyText)) {
                $violations[] = 'rating_only_invents_details';
            }
        }

        // Check positive highlight usage in mixed reviews
        if ($strategy->isMixed && $strategy->safePositiveHighlights !== []) {
            if (! $this->containsAnyHighlight($replyText, $strategy->safePositiveHighlights)) {
                $warnings[] = 'mixed_reply_ignores_positive_highlight';
            }
        }

        // Check for exact duplicate phrases (basic)
        if ($this->isTemplateOnlyReply($replyText)) {
            $warnings[] = 'reply_appears_template_only';
        }

        return [
            'passed' => $violations === [],
            'violations' => $violations,
            'warnings' => $warnings,
        ];
    }

    /**
     * Check if the reply lists too many negative categories.
     *
     * @param  array<int, string>  $broadIssueCategories
     */
    private function checkNegativeDetailAmplification(string $replyText, array $broadIssueCategories): ?string
    {
        $lowerReply = mb_strtolower($replyText);
        $mentionedCount = 0;

        foreach ($broadIssueCategories as $category) {
            $lowerCategory = mb_strtolower($category);
            if (str_contains($lowerReply, $lowerCategory)) {
                $mentionedCount++;
            }
        }

        // If 3+ negative categories are explicitly mentioned in the reply, that's amplification
        if ($mentionedCount >= 3) {
            return 'negative_reply_amplifies_too_many_details';
        }

        // Check for list-like patterns: "the food, service, and atmosphere"
        $patternCount = preg_match_all('/\b(food|service|atmosphere|wait|staff|price|drinks?|cleanliness|reservation)\b/ui', $replyText, $matches);
        if ($patternCount !== false && $patternCount >= 3) {
            return 'negative_reply_lists_complaints';
        }

        return null;
    }

    private function containsApology(string $text): bool
    {
        $lower = mb_strtolower($text);
        $apologyPatterns = [
            'sorry', 'apologi', 'apologize', 'apologise', 'regret',
            'fell short', 'did not meet', 'didn\'t meet',
            'scuze', 'scuzăm', 'scuzam', 'ne pare rău', 'ne pare rau',
            'lo siento', 'disculpe', 'disculpas', 'lamentamos',
            'désolé', 'desole', 'désolés', 'desoles',
            'entschuldigung', 'tut uns leid', 'bedauern',
            'ci dispiace', 'spiacenti',
            'desculpe', 'sentimos muito', 'lamentamos',
        ];

        foreach ($apologyPatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsAccountability(string $text): bool
    {
        $lower = mb_strtolower($text);
        $patterns = [
            'take this seriously', 'take your feedback seriously',
            'not the standard', 'not the experience', 'fell short',
            'learn more', 'make this right', 'follow up',
            'address this', 'look into this',
            'facem tot posibilul', 'ne dorim să îmbunătățim', 'luăm în serios',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsOfflineFollowUp(string $text): bool
    {
        $lower = mb_strtolower($text);
        $patterns = [
            'contact us', 'contact our', 'reach out', 'follow up directly',
            'management team', 'speak with', 'email us', 'call us',
            'contactați', 'contactati', 'contacta', 'echipa de management',
            'trimiteți-ne', 'trimiteti-ne', 'scrieți-ne', 'scrieti-ne',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsDefensiveLanguage(string $text): bool
    {
        $lower = mb_strtolower($text);
        $defensivePatterns = [
            'actually', 'but we', 'however we', 'that being said',
            'you should have', 'you could have', 'next time please',
            'our policy', 'as per our', 'contrary to',
            'de fapt', 'totuși', 'totusi', 'dar noi',
            'ar fi trebuit', 'data viitoare',
        ];

        $count = 0;
        foreach ($defensivePatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                $count++;
            }
        }

        return $count >= 2;
    }

    private function containsNamedEntityRepeats(string $replyText, string $reviewText): bool
    {
        // Find capitalized multi-word sequences in review text and check if they appear in reply
        preg_match_all('/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)\b/u', $reviewText, $matches);

        foreach ($matches[1] ?? [] as $namedEntity) {
            if (stripos($replyText, $namedEntity) !== false && strlen($namedEntity) > 4) {
                return true;
            }
        }

        return false;
    }

    private function containsInventedDetails(string $replyText): bool
    {
        $lower = mb_strtolower($replyText);
        $inventionPatterns = [
            'glad you enjoyed', 'happy you liked', 'great to hear you enjoyed',
            'wonderful that you', 'thanks for mentioning', 'we appreciate you highlighting',
            'bucuroși că v-a plăcut', 'ne bucurăm că',
        ];

        foreach ($inventionPatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $highlights
     */
    private function containsAnyHighlight(string $replyText, array $highlights): bool
    {
        $lowerReply = mb_strtolower($replyText);

        foreach ($highlights as $highlight) {
            if (str_contains($lowerReply, mb_strtolower($highlight))) {
                return true;
            }
        }

        return false;
    }

    private function isTemplateOnlyReply(string $replyText): bool
    {
        $normalized = mb_strtolower(Str::squish($replyText));

        $templatePhrases = [
            'thank you for sharing your feedback we really appreciate it',
            'thank you for the review we appreciate your feedback',
            'thank you for your feedback we appreciate it',
            'mulțumim pentru feedback apreciem',
            'mulțumim pentru recenzie apreciem',
        ];

        foreach ($templatePhrases as $template) {
            if ($normalized === $template) {
                return true;
            }
        }

        return false;
    }
}
