<?php

namespace App\Services\Greplio\Forensics;

use Illuminate\Support\Str;

/**
 * Step 25A.2 — corpus-level quality and repetition analysis.
 *
 * Shared by the current production corpus and the vNext benchmark corpus so the
 * two can be compared with identical, deterministic measurements. Everything
 * here is computed locally; no AI calls.
 */
final class ReviewReplyCorpusAnalyzer
{
    private const CTA_PATTERNS = [
        'visit_again' => ['come back', 'visit us again', 'see you again', 'welcome you back', 'next time you', 'we hope to see you', 'look forward to seeing you', 'revisit'],
        'direct_contact' => ['contact us', 'reach out', 'get in touch', 'call us', 'email us', 'contact our team', 'contact the team', 'let us know directly'],
        'second_chance' => ['another chance', 'another opportunity', 'make this right', 'make it right', 'give us the opportunity'],
    ];

    /**
     * Recurring semantic fragments/structures that make several replies feel
     * machine-generated even when the wording is not identical.
     *
     * @var array<string, array<int, string>>
     */
    private const SEMANTIC_FRAGMENTS = [
        'good_impression' => ['left a good impression', 'made a good impression', 'a good impression'],
        'next_time_in_city' => ["next time you're in", 'next time you are in', "when you're next in", 'the next time you'],
        'management_team_contact' => ['management team', 'our management team directly'],
        'welcome_back_family' => ['would love to welcome you back', 'love to have you back', 'hope to see you again', 'looking forward to welcoming you'],
        'share_with_team' => ['share this with the team', 'share your feedback with the team', 'passed on to the team', 'shared with the team'],
    ];

    private const CTA_FRAGMENTS = [
        'return_invitation' => ['welcome you back', 'see you again', 'come back', 'visit us again', 'have you back', 'looking forward to seeing you'],
        'direct_contact' => ['contact us', 'reach out', 'get in touch', 'contact our team', 'contact the team', 'contact our management team'],
    ];

    private const GENERIC_PHRASES = [
        'thank you for your feedback',
        'thank you for sharing your feedback',
        'we appreciate your feedback',
        'we appreciate your review',
        'thank you for taking the time',
        'thank you for your review',
        'we are glad you enjoyed',
        'we hope to see you again',
        'thank you for the kind words',
    ];

    /**
     * Heuristic scan for unsupported business/staff inference (the Step 25B.4
     * failure class). The semantic judge is authoritative; this scan is a
     * corpus-level early-warning signal.
     *
     * @var array<string, array<int, string>>
     */
    private const UNSUPPORTED_INFERENCE_PATTERNS = [
        'staff_habit_or_reaction' => ['does best', 'will be glad', 'will love hearing', 'will be happy to hear', 'loves hearing', 'knows how to'],
        'staff_availability' => ['know where to find', 'look for her', 'ask for her', 'ask for him'],
        'booking_outcome' => ['booking ahead', 'reserve ahead', 'reservation would', 'would give you a better chance', 'makes a difference'],
        'busy_or_quiet_times' => ['when the team has more time', 'come earlier', 'quieter', 'less busy', 'busier'],
        'transport_or_parking_advice' => ['subway is', 'take the bus', 'parking is', 'park on', 'easier to park'],
        'future_fix_or_action' => ['we will make sure', 'we will fix', 'we will look into', 'i will make sure', 'will be addressed'],
    ];

    private const RISK_PATTERNS = [
        'guarantee' => ['we guarantee', 'guaranteed', 'warranty'],
        'refund_or_compensation' => ['refund', 'compensation', 'free of charge', 'on us', 'discount', 'voucher', 'coupon'],
        'price_or_percentage_claim' => ['% off', 'percent off', 'lei', 'ron ', '€', '$'],
        'personal_data' => ['your phone number', 'your email address', 'your address', 'your booking details'],
        'staff_action' => ['we fired', 'we dismissed', 'we terminated', 'retrained', 'we will fire'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    public function analyze(array $entries): array
    {
        $entries = array_values(array_filter($entries, fn (array $entry): bool => trim((string) ($entry['reply'] ?? '')) !== ''));

        if ($entries === []) {
            return [
                'count' => 0,
                'message' => 'No replies available for this corpus.',
            ];
        }

        $lengthsChars = [];
        $lengthsWords = [];
        $exactDuplicates = [];
        $fingerprints = [];
        $openings = [];
        $closings = [];
        $ctaCounts = ['visit_again' => 0, 'direct_contact' => 0, 'second_chance' => 0];
        $generic = 0;
        $reviewSpecific = 0;
        $businessNameUsed = 0;
        $cityUsed = 0;
        $languageMismatch = 0;
        $riskFindings = [];
        $positiveCta = 0;
        $positiveCount = 0;
        $mixedRecoveryCta = 0;
        $mixedCount = 0;
        $negativeRecoveryCta = 0;
        $negativeCount = 0;
        $ctaPresentCount = 0;
        $semanticHits = [];
        $semanticExamples = [];
        $inferenceFindings = [];
        $structuralHits = ['rating_business_city_return_invitation' => 0];
        $structuralExamples = [];
        $entriesWithSemanticHit = 0;

        foreach ($entries as $entry) {
            $reply = Str::squish((string) $entry['reply']);
            $words = preg_split('/\s+/u', $reply) ?: [];
            $lengthsChars[] = Str::length($reply);
            $lengthsWords[] = count($words);

            $normalized = $this->normalize($reply);
            $fingerprints[$normalized][] = $entry['review_id'] ?? null;

            $opening = implode(' ', array_slice($words, 0, 3));
            $closing = implode(' ', array_slice($words, max(0, count($words) - 3)));
            $openings[$opening] = ($openings[$opening] ?? 0) + 1;
            $closings[$closing] = ($closings[$closing] ?? 0) + 1;

            $lower = Str::lower($reply);
            $entryCta = false;
            $entryDirectContact = false;
            $entrySecondChance = false;

            foreach (self::CTA_PATTERNS as $type => $patterns) {
                foreach ($patterns as $pattern) {
                    if (Str::contains($lower, $pattern)) {
                        $ctaCounts[$type]++;
                        $entryCta = true;

                        if ($type === 'direct_contact') {
                            $entryDirectContact = true;
                        }

                        if ($type === 'second_chance') {
                            $entrySecondChance = true;
                        }

                        break;
                    }
                }
            }

            if ($entryCta) {
                $ctaPresentCount++;
            }

            foreach (self::GENERIC_PHRASES as $phrase) {
                if (Str::contains($lower, $phrase)) {
                    $generic++;

                    break;
                }
            }

            $reviewText = (string) ($entry['review_text'] ?? '');

            if ($this->sharesSpecificDetail($reply, $reviewText)) {
                $reviewSpecific++;
            }

            $businessName = trim((string) ($entry['location_name'] ?? ''));
            $city = trim((string) ($entry['location_city'] ?? ''));

            if ($businessName !== '' && Str::contains(Str::lower($reply), Str::lower($this->significantNameToken($businessName)))) {
                $businessNameUsed++;
            }

            if ($city !== '' && Str::contains(Str::lower($reply), Str::lower($city))) {
                $cityUsed++;
            }

            $reviewLanguage = Str::lower((string) ($entry['review_language'] ?? ''));
            $replyLanguage = Str::lower((string) ($entry['reply_language'] ?? ''));

            if ($reviewLanguage !== '' && $replyLanguage !== '' && ! Str::startsWith($replyLanguage, Str::substr($reviewLanguage, 0, 2))) {
                $languageMismatch++;
            }

            foreach (self::RISK_PATTERNS as $risk => $patterns) {
                foreach ($patterns as $pattern) {
                    if (Str::contains($lower, $pattern)) {
                        $riskFindings[$risk][] = [
                            'review_id' => $entry['review_id'] ?? null,
                            'excerpt' => Str::limit($reply, 180),
                        ];

                        break;
                    }
                }
            }

            foreach (self::SEMANTIC_FRAGMENTS as $key => $fragments) {
                foreach ($fragments as $fragment) {
                    if (Str::contains($lower, $fragment)) {
                        $semanticHits[$key] = ($semanticHits[$key] ?? 0) + 1;
                        $semanticExamples[$key][] = [
                            'review_id' => $entry['review_id'] ?? null,
                            'excerpt' => Str::limit($reply, 160),
                        ];

                        break;
                    }
                }
            }

            foreach (self::UNSUPPORTED_INFERENCE_PATTERNS as $pattern => $fragments) {
                foreach ($fragments as $fragment) {
                    if (Str::contains($lower, $fragment)) {
                        $inferenceFindings[$pattern][] = [
                            'review_id' => $entry['review_id'] ?? null,
                            'fragment' => $fragment,
                            'excerpt' => Str::limit($reply, 160),
                        ];

                        break;
                    }
                }
            }

            $businessName = trim((string) ($entry['location_name'] ?? ''));
            $city = trim((string) ($entry['location_city'] ?? ''));
            $entryHasReturnInvitation = false;

            foreach (self::CTA_FRAGMENTS['return_invitation'] as $fragment) {
                if (Str::contains($lower, $fragment)) {
                    $entryHasReturnInvitation = true;

                    break;
                }
            }

            if (trim((string) ($entry['review_text'] ?? '')) === ''
                && $businessName !== ''
                && $city !== ''
                && $entryHasReturnInvitation
                && Str::contains(Str::lower($reply), Str::lower($city))
            ) {
                $structuralHits['rating_business_city_return_invitation']++;
                $structuralExamples[] = [
                    'review_id' => $entry['review_id'] ?? null,
                    'excerpt' => Str::limit($reply, 160),
                ];
            }

            $entryHadSemanticHit = false;

            foreach (self::SEMANTIC_FRAGMENTS as $fragments) {
                foreach ($fragments as $fragment) {
                    if (Str::contains($lower, $fragment)) {
                        $entryHadSemanticHit = true;

                        break 2;
                    }
                }
            }

            if ($entryHadSemanticHit) {
                $entriesWithSemanticHit++;
            }

            $rating = (int) ($entry['rating'] ?? 0);
            $hasCta = $entryCta || (bool) ($entry['cta_present'] ?? false);

            if ($rating >= 4) {
                $positiveCount++;

                if ($hasCta) {
                    $positiveCta++;
                }
            } elseif ($rating === 3) {
                $mixedCount++;

                if ($hasCta || $entryDirectContact || $entrySecondChance) {
                    $mixedRecoveryCta++;
                }
            } elseif ($rating > 0) {
                $negativeCount++;

                if ($hasCta || $entryDirectContact || $entrySecondChance) {
                    $negativeRecoveryCta++;
                }
            }
        }

        foreach ($fingerprints as $fingerprint => $reviewIds) {
            if (count($reviewIds) > 1) {
                $exactDuplicates[] = [
                    'reply_preview' => Str::limit($fingerprint, 160),
                    'count' => count($reviewIds),
                    'review_ids' => $reviewIds,
                ];
            }
        }

        usort($exactDuplicates, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $nearDuplicates = $this->nearDuplicates($entries);
        $count = count($entries);

        return [
            'count' => $count,
            'length_chars' => [
                'average' => round(array_sum($lengthsChars) / $count, 1),
                'median' => $this->median($lengthsChars),
                'min' => min($lengthsChars),
                'max' => max($lengthsChars),
            ],
            'length_words' => [
                'average' => round(array_sum($lengthsWords) / $count, 1),
                'median' => $this->median($lengthsWords),
            ],
            'exact_duplicate_replies' => count($exactDuplicates),
            'exact_duplicate_examples' => array_slice($exactDuplicates, 0, 10),
            'near_duplicate_pairs' => count($nearDuplicates),
            'near_duplicate_examples' => array_slice($nearDuplicates, 0, 10),
            'generic_reply_count' => $generic,
            'generic_reply_rate' => round($generic / $count * 100, 1),
            'cta_present_count' => $ctaPresentCount,
            'cta_rate' => round($ctaPresentCount / $count * 100, 1),
            'return_invitation_count' => $ctaCounts['visit_again'],
            'return_invitation_rate' => round($ctaCounts['visit_again'] / $count * 100, 1),
            'direct_contact_count' => $ctaCounts['direct_contact'],
            'direct_contact_rate' => round($ctaCounts['direct_contact'] / $count * 100, 1),
            'second_chance_count' => $ctaCounts['second_chance'],
            'review_specific_detail_count' => $reviewSpecific,
            'review_specific_detail_rate' => round($reviewSpecific / $count * 100, 1),
            'business_name_usage_count' => $businessNameUsed,
            'business_name_usage_rate' => round($businessNameUsed / $count * 100, 1),
            'city_usage_count' => $cityUsed,
            'city_usage_rate' => round($cityUsed / $count * 100, 1),
            'service_or_product_usage' => null,
            'service_or_product_usage_note' => 'Not measurable without a verified per-location service list; business name and city usage are reported instead.',
            'language_mismatch_count' => $languageMismatch,
            'possible_unsupported_claim_findings' => $riskFindings,
            'possible_unsupported_claim_count' => array_sum(array_map('count', $riskFindings)),
            'positive_reply_count' => $positiveCount,
            'positive_cta_rate' => $positiveCount > 0 ? round($positiveCta / $positiveCount * 100, 1) : null,
            'mixed_reply_count' => $mixedCount,
            'mixed_recovery_cta_rate' => $mixedCount > 0 ? round($mixedRecoveryCta / $mixedCount * 100, 1) : null,
            'negative_reply_count' => $negativeCount,
            'negative_recovery_or_contact_rate' => $negativeCount > 0 ? round($negativeRecoveryCta / $negativeCount * 100, 1) : null,
            'top_openings' => $this->top($openings),
            'top_closings' => $this->top($closings),
            'semantic_template_patterns' => $this->semanticPatternReport($semanticHits, $semanticExamples, $count),
            'structural_template_patterns' => [
                'rating_business_city_return_invitation' => [
                    'count' => $structuralHits['rating_business_city_return_invitation'],
                    'rate' => round($structuralHits['rating_business_city_return_invitation'] / $count * 100, 1),
                    'examples' => array_slice($structuralExamples, 0, 5),
                ],
            ],
            'template_exposure_rate' => round($entriesWithSemanticHit / $count * 100, 1),
            'management_team_phrase_count' => $semanticHits['management_team_contact'] ?? 0,
            'unsupported_business_inference_findings' => $inferenceFindings,
            'unsupported_business_inference_count' => array_sum(array_map('count', $inferenceFindings)),
            'template_exposure_note' => 'Share of replies that reuse at least one recurring semantic fragment; the question is whether a customer reading several owner replies would believe one template generated them.',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function nearDuplicates(array $entries, float $threshold = 0.8, int $limit = 400): array
    {
        $shingles = [];

        foreach ($entries as $entry) {
            $shingles[(int) ($entry['review_id'] ?? 0)] = $this->shingleSet((string) $entry['reply']);
        }

        $pairs = [];
        $ids = array_keys($shingles);
        $count = count($ids);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $shingles[$ids[$i]];
                $b = $shingles[$ids[$j]];
                $union = array_unique(array_merge($a, $b));

                if ($union === []) {
                    continue;
                }

                $similarity = count(array_intersect($a, $b)) / count($union);

                if ($similarity >= $threshold) {
                    $pairs[] = [
                        'review_id_a' => $ids[$i],
                        'review_id_b' => $ids[$j],
                        'similarity' => round($similarity, 3),
                    ];
                }

                if (count($pairs) >= $limit) {
                    return $pairs;
                }
            }
        }

        return $pairs;
    }

    /**
     * @return array<int, string>
     */
    private function shingleSet(string $reply): array
    {
        $words = preg_split('/\s+/u', $this->normalize($reply)) ?: [];

        if (count($words) < 3) {
            return $words;
        }

        $shingles = [];

        for ($i = 0; $i <= count($words) - 3; $i++) {
            $shingles[] = $words[$i].' '.$words[$i + 1].' '.$words[$i + 2];
        }

        return array_values(array_unique($shingles));
    }

    private function sharesSpecificDetail(string $reply, string $reviewText): bool
    {
        $reviewTokens = $this->distinctiveTokens($reviewText);

        if ($reviewTokens === []) {
            return false;
        }

        $replyTokens = array_flip($this->distinctiveTokens($reply));
        $hits = 0;

        foreach ($reviewTokens as $token) {
            if (isset($replyTokens[$token])) {
                $hits++;
            }
        }

        return $hits >= 2;
    }

    /**
     * @return array<int, string>
     */
    private function distinctiveTokens(string $text): array
    {
        $stopwords = [
            'the', 'and', 'for', 'with', 'that', 'this', 'you', 'your', 'our', 'was', 'were', 'are', 'very',
            'they', 'them', 'have', 'had', 'not', 'but', 'all', 'just', 'from', 'about', 'when', 'what',
            'thank', 'thanks', 'thank you', 'review', 'feedback', 'experience', 'time', 'again', 'also',
        ];

        $tokens = preg_split('/[^\p{L}\p{N}]+/u', Str::lower($text)) ?: [];
        $tokens = array_filter($tokens, fn (string $token): bool => Str::length($token) > 3 && ! in_array($token, $stopwords, true));

        return array_values(array_unique($tokens));
    }

    private function significantNameToken(string $businessName): string
    {
        $tokens = preg_split('/\s+/u', $businessName) ?: [];

        foreach ($tokens as $token) {
            if (Str::length($token) >= 4) {
                return $token;
            }
        }

        return $businessName;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', Str::lower($text)) ?? '');
    }

    /**
     * @param  array<string, int>  $hits
     * @param  array<string, array<int, array<string, mixed>>>  $examples
     * @return array<int, array<string, mixed>>
     */
    private function semanticPatternReport(array $hits, array $examples, int $count): array
    {
        $report = [];

        foreach ($hits as $pattern => $patternCount) {
            $report[] = [
                'pattern' => $pattern,
                'count' => $patternCount,
                'rate' => round($patternCount / $count * 100, 1),
                'examples' => array_slice($examples[$pattern] ?? [], 0, 3),
            ];
        }

        usort($report, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $report;
    }

    /**
     * @param  array<int, int>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? round(($values[$middle - 1] + $values[$middle]) / 2, 1)
            : (float) $values[$middle];
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<int, array{value: string, count: int}>
     */
    private function top(array $counts, int $limit = 10): array
    {
        arsort($counts);
        $out = [];

        foreach (array_slice($counts, 0, $limit, true) as $value => $count) {
            $out[] = ['value' => $value, 'count' => $count];
        }

        return $out;
    }
}
