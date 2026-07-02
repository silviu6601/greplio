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
        $language = strtolower((string) ($input->language ?? $input->originalLanguage ?? ''));
        $isRomanian = str_starts_with($language, 'ro');
        $isSpanish = str_starts_with($language, 'es');

        $draft = match ($input->replyStrategy) {
            'deescalate_risk' => $isRomanian
                ? 'Vă mulțumim că ne-ați semnalat acest lucru. Ne pare rău pentru situația descrisă. Echipa potrivită poate analiza mesajul și continua discuția pe canalul adecvat.'
                : ($isSpanish
                    ? 'Gracias por compartir esto con nosotros. Lamentamos la situación descrita. El equipo adecuado puede revisarlo con calma y continuar la conversación por el canal adecuado.'
                    : 'Thank you for bringing this to our attention. We are sorry for what you described. The right team can review it carefully through the appropriate channel.'),
            'address_complaint' => $this->negativeDraft($input, $businessName, $positiveDetails, $negativeDetails, $allDetails, $variant, $isRomanian, $isSpanish),
            'thank_positive' => $this->positiveDraft($input, $businessName, $positiveDetails, $allDetails, $variant, $isRomanian, $isSpanish),
            'invite_follow_up' => $this->followUpDraft($input, $businessName, $variant, $isRomanian, $isSpanish),
            'acknowledge_owner_replied' => $isRomanian
                ? 'Vă mulțumim încă o dată pentru feedback. Echipa noastră a răspuns deja și apreciază ocazia de a continua discuția.'
                : ($isSpanish
                    ? 'Gracias nuevamente por sus comentarios. Nuestro equipo ya respondió y agradece la oportunidad de continuar la conversación.'
                    : 'Thank you again for sharing your feedback. Our team has already responded and appreciates the opportunity to follow up.'),
            default => $isRomanian
                ? 'Vă mulțumim că v-ați făcut timp să ne scrieți.'
                : ($isSpanish ? 'Gracias por tomarse el tiempo de compartir sus comentarios.' : 'Thank you for taking the time to share your feedback.'),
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
    private function positiveDraft(ReviewReplyGenerationInput $input, ?string $businessName, array $positiveDetails, array $allDetails, int $variant, bool $isRomanian, bool $isSpanish): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyPositiveDraft($businessName, $variant, $isRomanian, $isSpanish);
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

        if ($isSpanish) {
            return match (true) {
                $businessName !== null && $detailText !== null && $variant === 0 => "Gracias por su reseña sobre {$businessName}. Nos alegra que {$detailText} haya destacado.",
                $businessName !== null && $detailText !== null => "Gracias por elegir {$businessName}. Agradecemos que mencionara {$detailText}.",
                $detailText !== null => "Gracias por su reseña. Nos alegra que {$detailText} haya destacado.",
                $businessName !== null => "Gracias por su reseña sobre {$businessName}.",
                default => 'Gracias por su reseña.',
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
    private function negativeDraft(ReviewReplyGenerationInput $input, ?string $businessName, array $positiveDetails, array $negativeDetails, array $allDetails, int $variant, bool $isRomanian, bool $isSpanish): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyNegativeDraft($businessName, $variant, $isRomanian, $isSpanish);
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

            return 'Mulțumim pentru feedback. Ne pare rău că vizita nu a lăsat impresia dorită. Dacă doriți, ne puteți trimite mai multe detalii.';
        }

        if ($isSpanish) {
            if ($isMixed) {
                return "Gracias por mencionar {$positiveDetail}. Lamentamos que {$negativeDetail} no haya estado la altura. Si desea, puede compartirnos más detalles.";
            }

            if ($negativeDetail !== null) {
                return match (true) {
                    $businessName !== null && $variant === 0 => "Gracias por compartir estos comentarios sobre {$businessName}. Lamentamos lo ocurrido con {$negativeDetail}. Si desea, puede compartirnos más detalles.",
                    default => "Gracias por compartir sus comentarios. Lamentamos lo ocurrido con {$negativeDetail}. Si desea, puede compartirnos más detalles.",
                };
            }

            return 'Gracias por compartir sus comentarios. Lamentamos que la visita no haya cumplido con las expectativas. Si desea, puede compartirnos más detalles.';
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

        return 'Thank you for sharing this feedback. We are sorry we fell short here. If you are open to it, please share a few more details with our team.';
    }

    private function followUpDraft(ReviewReplyGenerationInput $input, ?string $businessName, int $variant, bool $isRomanian, bool $isSpanish): string
    {
        if ($input->hasWrittenReview) {
            return $this->negativeDraft($input, $businessName, [], [], $this->cleanDetails($input->supportedDetails), $variant, $isRomanian, $isSpanish);
        }

        return $this->ratingOnlyNegativeDraft($businessName, $variant, $isRomanian, $isSpanish);
    }

    private function ratingOnlyPositiveDraft(?string $businessName, int $variant, bool $isRomanian, bool $isSpanish): string
    {
        if ($isRomanian) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Mulțumim pentru evaluarea de 5 stele. Apreciem sprijinul acordat pentru {$businessName}.",
                default => 'Mulțumim pentru evaluarea de 5 stele.',
            };
        }

        if ($isSpanish) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Gracias por la calificación de 5 estrellas. Agradecemos su apoyo a {$businessName}.",
                default => 'Gracias por la calificación de 5 estrellas.',
            };
        }

        return match (true) {
            $businessName !== null && $variant === 0 => "Thank you for the 5-star rating. We appreciate your support of {$businessName}.",
            default => 'Thank you for the 5-star rating.',
        };
    }

    private function ratingOnlyNegativeDraft(?string $businessName, int $variant, bool $isRomanian, bool $isSpanish): string
    {
        if ($isRomanian) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Ne pare rău că vizita la {$businessName} nu s-a ridicat la nivelul așteptărilor. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem ce s-a întâmplat.",
                default => 'Ne pare rău că vizita nu s-a ridicat la nivelul așteptărilor. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem ce s-a întâmplat.',
            };
        }

        if ($isSpanish) {
            return match (true) {
                $businessName !== null && $variant === 0 => "Lamentamos que su visita a {$businessName} no haya cumplido con las expectativas. Si desea compartir más detalles, nos ayudaría a entender lo ocurrido.",
                default => 'Lamentamos que su visita no haya cumplido con las expectativas. Si desea compartir más detalles, nos ayudaría a entender lo ocurrido.',
            };
        }

        return match (true) {
            $businessName !== null && $variant === 0 => "We're sorry your visit to {$businessName} did not meet expectations. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
            default => "We're sorry your visit did not meet expectations. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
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
