<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;

class RuleBasedReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    /**
     * @var array<int, string>
     */
    private array $genericTerms = [
        'experience',
        'feedback',
        'general',
        'review',
        'visit',
    ];

    public function providerSlug(): string
    {
        return 'rule_based_v1';
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        $businessName = $this->safeBusinessName($input->businessName ?? $input->locationName);
        $positiveDetails = $this->cleanDetails($input->supportedPositiveDetails);
        $negativeDetails = $this->cleanDetails($input->supportedNegativeDetails);
        $allDetails = $this->cleanDetails($input->supportedDetails);
        $variant = $input->reviewId % 3;
        $isRomanian = str_starts_with(strtolower((string) ($input->language ?? $input->originalLanguage ?? '')), 'ro');

        $draft = match ($input->replyStrategy) {
            'deescalate_risk' => $isRomanian
                ? 'Vă mulțumim că ne-ați semnalat acest lucru. Ne pare rău pentru situația descrisă. Echipa potrivită poate analiza mesajul și continua discuția pe canalul adecvat.'
                : 'Thank you for bringing this to our attention. We are sorry to hear about this experience. We would like the right team to review it carefully and follow up through the appropriate channel.',
            'address_complaint' => $this->negativeDraft($input, $businessName, $positiveDetails, $negativeDetails, $allDetails, $variant, $isRomanian),
            'thank_positive' => $this->positiveDraft($input, $businessName, $positiveDetails, $allDetails, $variant, $isRomanian),
            'invite_follow_up' => $this->followUpDraft($input, $businessName, $variant, $isRomanian),
            'acknowledge_owner_replied' => $isRomanian
                ? 'Vă mulțumim încă o dată pentru feedback. Echipa noastră a răspuns deja și apreciază ocazia de a continua discuția.'
                : 'Thank you again for sharing your feedback. Our team has already responded and appreciates the opportunity to follow up.',
            default => $isRomanian
                ? 'Vă mulțumim că v-ați făcut timp să ne scrieți.'
                : 'Thank you for taking the time to share your feedback.',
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
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $allDetails
     */
    private function positiveDraft(ReviewReplyGenerationInput $input, ?string $businessName, array $positiveDetails, array $allDetails, int $variant, bool $isRomanian): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyPositiveDraft($businessName, $variant, $isRomanian);
        }

        $details = array_slice($positiveDetails !== [] ? $positiveDetails : $allDetails, 0, 2);
        $detailText = $this->joinDetails($details, $isRomanian ? 'și' : 'and');

        if ($isRomanian) {
            return match (true) {
                $businessName !== null && $detailText !== null && $variant === 0 => "Mulțumim pentru recenzia frumoasă despre {$businessName}. Ne bucurăm că v-au plăcut {$detailText}.",
                $businessName !== null && $detailText !== null => "Vă mulțumim că ați ales {$businessName}. Apreciem că ați menționat {$detailText}.",
                $detailText !== null => "Mulțumim pentru recenzie. Ne bucurăm că v-au plăcut {$detailText}.",
                $businessName !== null => "Mulțumim pentru recenzie și pentru vizita la {$businessName}.",
                default => 'Mulțumim pentru recenzie și pentru cuvintele frumoase.',
            };
        }

        return match (true) {
            $businessName !== null && $detailText !== null && $variant === 0 => "Thank you for the kind review of {$businessName}. We are glad the {$detailText} stood out.",
            $businessName !== null && $detailText !== null => "Thank you for choosing {$businessName}. We appreciate your note about the {$detailText}.",
            $detailText !== null => "Thank you for the kind review. We are glad the {$detailText} stood out.",
            $businessName !== null => "Thank you for the kind review of {$businessName}. We appreciate you taking the time to share it.",
            default => 'Thank you for the kind review. We appreciate you taking the time to share it.',
        };
    }

    /**
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $negativeDetails
     * @param  array<int, string>  $allDetails
     */
    private function negativeDraft(ReviewReplyGenerationInput $input, ?string $businessName, array $positiveDetails, array $negativeDetails, array $allDetails, int $variant, bool $isRomanian): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyNegativeDraft($businessName, $variant, $isRomanian);
        }

        $negativeDetail = $negativeDetails[0] ?? $allDetails[0] ?? null;
        $positiveDetail = $positiveDetails[0] ?? null;
        $isMixed = $positiveDetail !== null && $negativeDetail !== null && $positiveDetail !== $negativeDetail && (int) ($input->rating ?? 0) >= 3;

        if ($isRomanian) {
            if ($isMixed) {
                return "Mulțumim că ați menționat {$positiveDetail}. Ne pare rău că {$negativeDetail} nu a fost la același nivel. Dacă doriți, ne puteți trimite mai multe detalii.";
            }

            if ($negativeDetail !== null) {
                return match (true) {
                    $businessName !== null && $variant === 0 => "Vă mulțumim pentru feedback despre {$businessName}. Ne pare rău pentru {$negativeDetail}. Dacă doriți, ne puteți trimite mai multe detalii pentru a înțelege mai bine situația.",
                    default => "Mulțumim pentru feedback. Ne pare rău pentru {$negativeDetail}. Dacă doriți, ne puteți trimite mai multe detalii pentru a înțelege mai bine situația.",
                };
            }

            return 'Mulțumim pentru feedback. Ne pare rău că experiența nu a fost cea dorită. Dacă doriți, ne puteți trimite mai multe detalii.';
        }

        if ($isMixed) {
            return "Thank you for mentioning the {$positiveDetail}. We are sorry the {$negativeDetail} did not meet expectations. If you are open to it, please share a few more details with our team.";
        }

        if ($negativeDetail !== null) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Thank you for sharing this feedback about {$businessName}. We are sorry the {$negativeDetail} missed the mark. If you are open to it, please share a few more details with our team.",
                default => "Thank you for sharing this feedback. We are sorry the {$negativeDetail} missed the mark. If you are open to it, please share a few more details with our team.",
            };
        }

        return 'Thank you for sharing this feedback. We are sorry we missed the mark. If you are open to it, please share a few more details with our team.';
    }

    private function followUpDraft(ReviewReplyGenerationInput $input, ?string $businessName, int $variant, bool $isRomanian): string
    {
        if ($input->hasWrittenReview) {
            return $this->negativeDraft($input, $businessName, [], [], $this->cleanDetails($input->supportedDetails), $variant, $isRomanian);
        }

        return $this->ratingOnlyNegativeDraft($businessName, $variant, $isRomanian);
    }

    private function ratingOnlyPositiveDraft(?string $businessName, int $variant, bool $isRomanian): string
    {
        if ($isRomanian) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Mulțumim pentru recenzie și pentru nota oferită {$businessName}.",
                default => 'Mulțumim pentru recenzie și pentru nota oferită.',
            };
        }

        return match (true) {
            $businessName !== null && $variant === 0 => "Thank you for the review and for choosing {$businessName}.",
            default => 'Thank you for the review and for taking the time to rate us.',
        };
    }

    private function ratingOnlyNegativeDraft(?string $businessName, int $variant, bool $isRomanian): string
    {
        if ($isRomanian) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Vă mulțumim pentru feedback despre {$businessName}. Ne pare rău că nu a fost o experiență mai bună. Dacă doriți, ne puteți trimite mai multe detalii.",
                default => 'Vă mulțumim pentru feedback. Ne pare rău că nu a fost o experiență mai bună. Dacă doriți, ne puteți trimite mai multe detalii.',
            };
        }

        return match (true) {
            $businessName !== null && $variant === 0 => "Thank you for the feedback about {$businessName}. We are sorry we did not earn a better experience. If you are open to it, please share a few more details with our team.",
            default => 'Thank you for the feedback. We are sorry we did not earn a better experience. If you are open to it, please share a few more details with our team.',
        };
    }

    private function safeBusinessName(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $name = str((string) $value)
            ->replaceMatches('/https?:\/\/\S+/i', '')
            ->replaceMatches('/[^\p{L}\p{N}& .,\'-]/u', ' ')
            ->squish()
            ->limit(60, '')
            ->toString();

        return filled($name) ? $name : null;
    }

    /**
     * @param  array<int, string>  $details
     * @return array<int, string>
     */
    private function cleanDetails(array $details): array
    {
        $cleaned = [];

        foreach ($details as $detail) {
            $normalized = mb_strtolower(trim($detail));

            if ($normalized === '' || in_array($normalized, $this->genericTerms, true) || array_key_exists($normalized, $cleaned)) {
                continue;
            }

            $cleaned[$normalized] = $detail;
        }

        return array_values($cleaned);
    }

    /**
     * @param  array<int, string>  $details
     */
    private function joinDetails(array $details, string $conjunction): ?string
    {
        if ($details === []) {
            return null;
        }

        if (count($details) === 1) {
            return $details[0];
        }

        return implode(' '.$conjunction.' ', [$details[0], $details[1]]);
    }
}
