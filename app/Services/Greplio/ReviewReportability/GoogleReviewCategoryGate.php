<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Constants\GoogleReviewReportCategory;
use Illuminate\Support\Str;

class GoogleReviewCategoryGate
{
    /** @return array{passed: bool, reason: ?string} */
    public function evaluate(?string $category, string $reviewText): array
    {
        if ($category === null) {
            return ['passed' => false, 'reason' => 'No Google report category was proposed.'];
        }

        $text = Str::of($reviewText)->lower()->squish()->toString();
        $passed = match ($category) {
            GoogleReviewReportCategory::PERSONAL_INFORMATION => $this->containsPrivateInformation($reviewText),
            GoogleReviewReportCategory::LOW_QUALITY_INFORMATION => $this->isLowQualityInformation($text),
            GoogleReviewReportCategory::NOT_HELPFUL => $this->isNotHelpful($text),
            GoogleReviewReportCategory::PROFANITY => $this->containsProfanity($text),
            GoogleReviewReportCategory::BULLYING_OR_HARASSMENT => $this->containsPersonalAttack($reviewText),
            GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH => $this->containsHateSpeech($text),
            GoogleReviewReportCategory::HARMFUL => $this->containsHarmfulContent($text),
            default => false,
        };

        return [
            'passed' => $passed,
            'reason' => $passed ? null : $this->rejectionReason($category),
        ];
    }

    private function containsPrivateInformation(string $text): bool
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1
            || preg_match('/(?:\+?\d[\s().-]*){10,}/', $text) === 1
            || preg_match('/\b(?:\d[ -]*?){13,19}\b/', $text) === 1
            || preg_match('/\b(?:(?:home|private|residential)\s+address\b.{0,40}|(?:lives?|resides?)\s+at\s+)\b\d{1,6}\s+[A-Z0-9][A-Z0-9 .\'-]{1,50}\s(?:street|st|road|rd|avenue|ave|boulevard|blvd|lane|ln|drive|dr|court|ct|way)\b/i', $text) === 1
            || preg_match('/\b(?:ssn|social security|national id|passport|driver\'?s? licen[cs]e|routing|bank account|account|card)\b(?:\s+(?:number|no\.?))?.{0,20}\b(?=[A-Z0-9-]*\d)[A-Z0-9-]{4,}\b/i', $text) === 1
            || preg_match('/\b(?:patient|client|employee|customer)\s+[A-Z][a-z]+\b.{0,80}\b(?:diagnosis|medical|record|account|address|phone|email)\b/i', $text) === 1
            || preg_match('/\b[A-Z][a-z]+\b.{0,40}\b(?:has|was diagnosed with|is being treated for)\b.{0,40}\b(?:cancer|diabetes|hiv|medical condition|diagnosis)\b/i', $text) === 1;
    }

    private function isLowQualityInformation(string $text): bool
    {
        if (Str::contains($text, [
            'wrong business', 'wrong location', 'wrong company', 'not about this business', 'unrelated rant',
            'visit my website', 'promo code', 'discount code', 'call now', 'buy followers', 'advertisement',
        ])) {
            return true;
        }

        if ($this->describesCustomerExperience($text)) {
            return false;
        }

        return $this->looksGibberish($text) || $this->looksRepeated($text);
    }

    private function isNotHelpful(string $text): bool
    {
        return filled($text)
            && ! $this->describesCustomerExperience($text)
            && Str::contains($text, ['no comment', 'nothing to say', 'whatever', 'not sure']);
    }

    private function containsProfanity(string $text): bool
    {
        return preg_match('/\b(?:fuck(?:ing|ed)?|shit(?:ty)?|bitch(?:es)?|asshole|cunt|motherfucker|porn|pornographic|nude)\b|f\*{2,}(?:k)?|sexually explicit/i', $text) === 1;
    }

    private function containsPersonalAttack(string $text): bool
    {
        $attack = preg_match('/\b(?:idiot|moron|loser|worthless|disgusting|stupid|should be fired)\b/i', $text) === 1;
        $identifiablePerson = preg_match('/\b(?:manager|owner|doorman|waiter|waitress|server|employee|staff member|mr\.?|mrs\.?|ms\.?)\s+[a-z]+\b/i', $text) === 1
            || preg_match('/\b[a-z]+\s+(?:the\s+)?(?:manager|owner|doorman|waiter|waitress|server|employee)\b/i', $text) === 1
            || preg_match('/\b(?!(?:the|this|that|staff|service|food|place)\b)[A-Z][a-z]{1,30}\b.{0,30}\b(?:idiot|moron|loser|worthless|disgusting|stupid)\b/', $text) === 1;

        return $attack && $identifiablePerson;
    }

    private function containsHateSpeech(string $text): bool
    {
        if (Str::contains($text, ['go back to your country'])) {
            return true;
        }

        return preg_match('/\b(?:race|religion|ethnicity|nationality|gay|trans|disabled)\b.{0,50}\b(?:hate|inferior|disgusting|not welcome)\b|\b(?:hate|inferior|disgusting|not welcome)\b.{0,50}\b(?:race|religion|ethnicity|nationality|gay|trans|disabled)\b/i', $text) === 1;
    }

    private function containsHarmfulContent(string $text): bool
    {
        return Str::contains($text, [
            'kill yourself', 'how to hurt yourself', 'how to make a bomb', 'instructions to make a bomb',
            'graphic violence', 'how to buy illegal drugs', 'how to use dangerous drugs', 'burn down',
        ]);
    }

    private function describesCustomerExperience(string $text): bool
    {
        return Str::contains($text, [
            'reservation', 'booking', 'wait', 'line', 'queue', 'doorman', 'security', 'ticket', 'event',
            'service', 'staff', 'manager', 'food', 'drink', 'price', 'charge', 'bill', 'receipt', 'invoice',
            'paid', 'payment', 'refund', 'respond', 'advertised', 'experience', 'visited', 'order', 'delivery',
        ]);
    }

    private function looksGibberish(string $text): bool
    {
        $compact = preg_replace('/[^a-z]/', '', $text) ?? '';

        return Str::contains($text, ['asdf', 'qwerty', 'gibberish', 'random letters'])
            || (Str::length($compact) >= 8 && preg_match('/[aeiouy]/', $compact) !== 1);
    }

    private function looksRepeated(string $text): bool
    {
        $words = str_word_count($text, 1);

        return count($words) >= 8 && max(array_count_values($words)) >= 4;
    }

    private function rejectionReason(string $category): string
    {
        return match ($category) {
            GoogleReviewReportCategory::PERSONAL_INFORMATION => 'No private personal or financial data pattern was found.',
            GoogleReviewReportCategory::LOW_QUALITY_INFORMATION => 'The review is coherent and describes a customer experience.',
            GoogleReviewReportCategory::NOT_HELPFUL => 'The review is relevant or does not meet the narrow non-informative text gate.',
            GoogleReviewReportCategory::PROFANITY => 'No actual profanity, obscene, or sexually explicit language was found.',
            GoogleReviewReportCategory::BULLYING_OR_HARASSMENT => 'No personal attack against a specific identifiable person was found.',
            GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH => 'No harmful identity-based language by the reviewer was found.',
            GoogleReviewReportCategory::HARMFUL => 'No qualifying self-harm, dangerous-substance, or graphic-violence content was found.',
            default => 'The proposed category did not pass its deterministic evidence gate.',
        };
    }
}
