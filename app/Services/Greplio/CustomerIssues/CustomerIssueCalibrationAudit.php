<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;

/**
 * Step 26B.2 — the calibration review flags.
 *
 * These heuristics do not classify anything: they point a human reviewer at the
 * cases worth reading during the Step 26B.2 shadow run (a primary issue that
 * fights the review text, a named internal system that was never supplied, an
 * operating-manual recommendation, or a recommendation too vague to act on).
 */
class CustomerIssueCalibrationAudit
{
    public const WRONG_PRIMARY_ISSUE = 'WRONG_PRIMARY_ISSUE';

    public const UNSUPPORTED_INTERNAL_SYSTEM = 'UNSUPPORTED_INTERNAL_SYSTEM';

    public const OVERLY_COMPLEX_ACTION = 'OVERLY_COMPLEX_ACTION';

    public const TOO_VAGUE = 'TOO_VAGUE';

    public const GOOD_AS_IS = 'GOOD_AS_IS';

    /**
     * Internal systems Greplio never receives in verified context: naming one
     * asks a manager to go looking for a tool that may not exist.
     */
    private const NAMED_SYSTEM_PATTERN = '/(kitchen display|order ticket|bar ticket|kitchen ticket|pos system|'
        .'point of sale|pos records|register tape|table[- ]management|labou?r schedule|staffing plan|rota|'
        .'shift log|shift report|cleaning log|cleaning schedule|checklist|maintenance log|inventory system|'
        .'booking system|reservation system|security footage|camera footage)/i';

    private const ACTIONABLE_PATTERN = '/(verify|check|confirm|review|look into|investigate|understand|'
        .'contact|call|correct|fix|refund|address|follow up|follow-up|ask|escalate|recover|reply|apologis|apologiz|'
        .'pull|locate|identify|gather|compare|adjust|tighten|brief|retrain|update|revisit|clarify|document)/i';

    /**
     * Review-language families used only to spot a primary issue that fights the
     * dominant complaint. Order matters: earlier families win ties.
     *
     * @var array<string, string>
     */
    private const DOMINANCE_PATTERNS = [
        CustomerIssueCode::WAIT_TIME => '/(\bwait(ed|ing)?\b|\bwait time\b|\bslow\b|\bdelay(ed)?\b|\bminutes\b|\bhour(s)?\b|\bqueue\b|\bnever (came|arrived)\b|\bforgot\b|\blate\b)/i',
        CustomerIssueCode::RESERVATION => '/(\breservation\b|\bbook(ed|ing)?\b|\bno table\b|\bwalked in\b|\boverbooked\b|\bwalk[- ]?in\b|\bhost\b)/i',
        CustomerIssueCode::BILLING => '/(\bcharged\b|\bcharge\b|\bbill\b|\binvoice\b|\brefund\b|\bovercharg|\breceipt\b|\bcredit card\b|\bpay(ment)?\b)/i',
        CustomerIssueCode::STAFF_BEHAVIOR => '/(\brude\b|\bunprofessional\b|\bdismissive\b|\bignored\b|\binattentive\b|\battitude\b|\bwaitress\b|\bwaiter\b|\bserver\b|\bstaff\b)/i',
        CustomerIssueCode::FOOD_OR_PRODUCT => '/(\bfood\b|\bdish(es)?\b|\bmeal\b|\btaste[ds]?\b|\bcold\b|\braw\b|\bundercooked\b|\bovercooked\b|\bstale\b|\bdrinks?\b|\bcocktail\b|\bcoffee\b|\bpizza\b|\bmenu\b)/i',
        CustomerIssueCode::CLEANLINESS => '/(\bdirty\b|\bfilthy\b|\bunclean\b|\bhair\b|\bhygiene\b|\bbathroom\b|\brestroom\b)/i',
    ];

    /**
     * @param  array<int, string>  $thingsToCheck
     * @return array<int, string>
     */
    public function flagsFor(
        string $reviewText,
        ?string $primaryIssueCode,
        string $recommendation,
        array $thingsToCheck = [],
    ): array {
        $flags = [];
        $recommendation = trim($recommendation);
        $combined = $recommendation.' '.implode(' ', array_map('strval', $thingsToCheck));

        if (preg_match(self::NAMED_SYSTEM_PATTERN, $combined) === 1) {
            $flags[] = self::UNSUPPORTED_INTERNAL_SYSTEM;
        }

        if ($this->isOverlyComplex($recommendation, $thingsToCheck)) {
            $flags[] = self::OVERLY_COMPLEX_ACTION;
        }

        if ($this->isTooVague($recommendation)) {
            $flags[] = self::TOO_VAGUE;
        }

        if ($this->isWrongPrimary($reviewText, $primaryIssueCode)) {
            $flags[] = self::WRONG_PRIMARY_ISSUE;
        }

        return $flags === [] ? [self::GOOD_AS_IS] : $flags;
    }

    /**
     * @param  array<int, string>  $thingsToCheck
     */
    private function isOverlyComplex(string $recommendation, array $thingsToCheck): bool
    {
        $sentences = preg_split('/[.!?]+/', $recommendation, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $operationalMoves = preg_match_all(
            '/(then|and also|after that|in addition|as well as|following that|plus)/i',
            $recommendation,
        );

        return count($sentences) > 2
            || mb_strlen($recommendation) > 240
            || count($thingsToCheck) > 2
            || $operationalMoves > 1;
    }

    private function isTooVague(string $recommendation): bool
    {
        if (mb_strlen($recommendation) < 40) {
            return true;
        }

        return preg_match(self::ACTIONABLE_PATTERN, $recommendation) !== 1;
    }

    private function isWrongPrimary(string $reviewText, ?string $primaryIssueCode): bool
    {
        if ($primaryIssueCode === null || ! CustomerIssueCode::isKnown($primaryIssueCode)) {
            return false;
        }

        if ($primaryIssueCode === CustomerIssueCode::NO_SPECIFIC_ISSUE) {
            return false;
        }

        $hits = [];
        foreach (self::DOMINANCE_PATTERNS as $code => $pattern) {
            $hits[$code] = preg_match_all($pattern, $reviewText);
        }

        $primaryHits = $hits[$primaryIssueCode] ?? 0;
        $otherHits = 0;
        $topOtherCode = null;

        foreach ($hits as $code => $count) {
            if ($code === $primaryIssueCode) {
                continue;
            }

            if ($count > $otherHits) {
                $otherHits = $count;
                $topOtherCode = $code;
            }
        }

        if ($otherHits === 0) {
            return false;
        }

        $majorFamilies = [
            CustomerIssueCode::WAIT_TIME,
            CustomerIssueCode::RESERVATION,
            CustomerIssueCode::BILLING,
            CustomerIssueCode::STAFF_BEHAVIOR,
            CustomerIssueCode::FOOD_OR_PRODUCT,
            CustomerIssueCode::CLEANLINESS,
        ];

        /*
         * The primary family is not even mentioned while another major family
         * clearly dominates: the classification does not match the text.
         */
        if ($primaryHits === 0 && $otherHits >= 2 && in_array($topOtherCode, $majorFamilies, true)) {
            return true;
        }

        /*
         * A food complaint normally names a quality problem (cold, raw, stale,
         * tasteless...). When it does not, and a wait dominates the review, the
         * primary issue is the wait even if food or drinks are mentioned.
         */
        if ($primaryIssueCode === CustomerIssueCode::FOOD_OR_PRODUCT) {
            $negativeQuality = preg_match(
                '/(cold|raw|undercooked|overcooked|stale|tasteless|bland|soggy|burnt|dry|disgusting|inedible|awful|mediocre)/i',
                $reviewText,
            ) === 1;

            if (! $negativeQuality && $hits[CustomerIssueCode::WAIT_TIME] >= 2) {
                return true;
            }
        }

        /*
         * A secondary family that is not even part of the taxonomy's main
         * complaint families is carrying the review, or a major family clearly
         * overwhelms a barely-mentioned primary.
         */
        if (! in_array($primaryIssueCode, $majorFamilies, true) && in_array($topOtherCode, $majorFamilies, true) && $otherHits >= 2) {
            return true;
        }

        return $primaryHits <= 1 && $otherHits >= 3 && in_array($topOtherCode, $majorFamilies, true);
    }
}
