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
        $language = $this->languageCode($input);
        $understanding = (array) data_get($input->reviewAnalysis, 'review_understanding', []);
        $positiveDetails = $this->cleanDetails(array_merge(
            (array) ($understanding['exact_highlights'] ?? []),
            $input->supportedPositiveDetails,
            $input->supportedDetails,
        ));
        $negativeDetails = $this->cleanDetails(array_merge(
            (array) ($understanding['explicit_complaints'] ?? []),
            $input->supportedNegativeDetails,
        ));

        $draft = match ($input->replyStrategy) {
            'deescalate_risk' => $this->negativeWrittenDraft($negativeDetails, $language),
            'address_complaint' => $this->negativeWrittenDraft($negativeDetails, $language),
            'thank_positive' => $this->positiveWrittenDraft($positiveDetails, $language),
            'invite_follow_up' => $this->ratingOnlyDraft((int) ($input->rating ?? 0), $language),
            'acknowledge_owner_replied' => $this->ownerRepliedDraft($language),
            default => $this->neutralDraft($language),
        };

        if (! $input->hasWrittenReview) {
            $draft = $this->ratingOnlyDraft((int) ($input->rating ?? 0), $language);
        } elseif ($input->reviewMode === 'mixed_written') {
            $draft = $this->mixedWrittenDraft($positiveDetails, $negativeDetails, $language);
        } elseif ($input->reviewMode === 'positive_written' && $this->looksPlayful((string) $input->reviewText)) {
            $draft = $this->playfulPositiveDraft($language);
        }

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
     * @param  array<int, string>  $details
     */
    private function positiveWrittenDraft(array $details, string $language): string
    {
        $detailText = $this->joinDetails(array_slice($details, 0, 4), $this->conjunction($language));

        return match ($language) {
            'ro' => $detailText !== null ? "Mulțumim! Ne bucurăm că ați apreciat {$detailText}." : 'Mulțumim pentru recenzie și pentru cuvintele frumoase.',
            'es' => $detailText !== null ? "¡Gracias! Nos alegra saber que disfrutaste {$this->withArticle($detailText, $language)}." : '¡Gracias por la reseña!',
            'fr' => $detailText !== null ? "Merci ! Nous sommes ravis que {$this->withArticle($detailText, $language)} vous ait plu." : 'Merci pour votre avis.',
            'de' => $detailText !== null ? "Vielen Dank. Es freut uns, dass {$this->withArticle($detailText, $language)} positiv aufgefallen ist." : 'Vielen Dank für Ihre Bewertung.',
            'it' => $detailText !== null ? "Grazie! Ci fa piacere sapere che {$this->withArticle($detailText, $language)} ti sia piaciut{$this->itSuffix($detailText)}." : 'Grazie per la tua recensione.',
            'pt' => $detailText !== null ? "Obrigado! Ficamos felizes em saber que {$this->withArticle($detailText, $language)} agradou." : 'Obrigado pela avaliação.',
            default => $detailText !== null ? "Thank you! We're glad you enjoyed {$detailText}." : 'Thank you for the review. We appreciate your support.',
        };
    }

    /**
     * @param  array<int, string>  $details
     */
    private function negativeWrittenDraft(array $details, string $language): string
    {
        $detailText = $this->joinDetails(array_slice($details, 0, 2), $this->conjunction($language));

        return match ($language) {
            'ro' => $detailText !== null ? "Mulțumim pentru feedback. Ne pare rău pentru {$detailText} și apreciem ocazia de a îmbunătăți lucrurile." : 'Mulțumim pentru feedback. Ne pare rău că experiența nu s-a ridicat la nivelul așteptărilor.',
            'es' => $detailText !== null ? "Gracias por compartir estos comentarios. Lamentamos lo ocurrido con {$detailText} y agradecemos la oportunidad de mejorar." : 'Gracias por sus comentarios. Lamentamos que la experiencia no haya cumplido con las expectativas.',
            'fr' => $detailText !== null ? "Merci pour votre retour. Nous sommes désolés pour {$detailText} et apprécions l'occasion de nous améliorer." : "Merci pour votre retour. Nous sommes désolés que l'expérience n'ait pas répondu aux attentes.",
            'de' => $detailText !== null ? "Vielen Dank für Ihr Feedback. Es tut uns leid wegen {$detailText}, und wir schätzen die Möglichkeit, uns zu verbessern." : 'Vielen Dank für Ihr Feedback. Es tut uns leid, dass die Erfahrung nicht den Erwartungen entsprochen hat.',
            'it' => $detailText !== null ? "Grazie per il feedback. Ci dispiace per {$detailText} e apprezziamo l'occasione per migliorare." : "Grazie per il feedback. Ci dispiace che l'esperienza non sia stata all'altezza delle aspettative.",
            'pt' => $detailText !== null ? "Obrigado pelo feedback. Lamentamos o problema com {$detailText} e agradecemos a oportunidade de melhorar." : 'Obrigado pelo feedback. Lamentamos que a experiência não tenha correspondido às expectativas.',
            default => $detailText !== null ? "Thank you for sharing this feedback. We're sorry about {$detailText}, and we appreciate the chance to improve." : "Thank you for the feedback. We're sorry your experience did not meet expectations.",
        };
    }

    /**
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $negativeDetails
     */
    private function mixedWrittenDraft(array $positiveDetails, array $negativeDetails, string $language): string
    {
        $positive = $this->joinDetails(array_slice($positiveDetails, 0, 2), $this->conjunction($language));
        $negative = $this->joinDetails(array_slice($negativeDetails, 0, 2), $this->conjunction($language));

        if ($positive === null || $negative === null) {
            return $negative !== null ? $this->negativeWrittenDraft($negativeDetails, $language) : $this->positiveWrittenDraft($positiveDetails, $language);
        }

        return match ($language) {
            'ro' => "Mulțumim pentru feedback. Ne bucurăm că ați apreciat {$positive}, iar pentru {$negative} ne pare rău și vom ține cont.",
            'es' => "Gracias por compartirlo. Nos alegra que {$positive} te haya gustado, y lamentamos lo ocurrido con {$negative}.",
            'fr' => "Merci pour votre retour. Nous sommes ravis que {$positive} vous ait plu, et nous sommes désolés pour {$negative}.",
            'de' => "Vielen Dank für Ihr Feedback. Es freut uns, dass {$positive} positiv aufgefallen ist, und es tut uns leid wegen {$negative}.",
            'it' => "Grazie per il feedback. Ci fa piacere che {$positive} ti sia piaciuto, e ci dispiace per {$negative}.",
            'pt' => "Obrigado pelo feedback. Ficamos felizes que {$positive} tenha agradado, e lamentamos o problema com {$negative}.",
            default => "Thank you for the feedback. We're glad you enjoyed {$positive}, and we're sorry about {$negative}.",
        };
    }

    private function ratingOnlyDraft(int $rating, string $language): string
    {
        if ($rating >= 5) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluarea de 5 stele. Apreciem sprijinul dumneavoastră.',
                'es' => 'Gracias por la calificación de 5 estrellas. Agradecemos tu apoyo.',
                'fr' => 'Merci pour cette note de 5 étoiles. Nous apprécions votre soutien.',
                'de' => 'Vielen Dank für die 5-Sterne-Bewertung. Wir wissen Ihre Unterstützung zu schätzen.',
                'it' => 'Grazie per la valutazione di 5 stelle. Apprezziamo il tuo supporto.',
                'pt' => 'Obrigado pela avaliação de 5 estrelas. Agradecemos o seu apoio.',
                default => 'Thank you for the 5-star rating. We appreciate your feedback.',
            };
        }

        if ($rating === 4) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluarea de 4 stele. Apreciem feedbackul dumneavoastră.',
                'es' => 'Gracias por la calificación de 4 estrellas. Agradecemos tus comentarios.',
                'fr' => 'Merci pour cette note de 4 étoiles. Nous apprécions votre retour.',
                'de' => 'Vielen Dank für die 4-Sterne-Bewertung. Wir schätzen Ihr Feedback.',
                'it' => 'Grazie per la valutazione di 4 stelle. Apprezziamo il tuo feedback.',
                'pt' => 'Obrigado pela avaliação de 4 estrelas. Agradecemos o seu feedback.',
                default => 'Thank you for the 4-star rating. We appreciate your feedback.',
            };
        }

        if ($rating === 3) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluare. Apreciem feedbackul dumneavoastră și vom continua să îmbunătățim lucrurile.',
                default => 'Thank you for the rating. We appreciate your feedback and will keep working to improve.',
            };
        }

        return match ($language) {
            'ro' => 'Ne pare rău că experiența nu s-a ridicat la nivelul așteptărilor. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem ce s-a întâmplat.',
            'es' => 'Lamentamos que la experiencia no haya cumplido con las expectativas. Si quieres compartir más detalles, nos ayudaría a entender lo ocurrido.',
            'fr' => "Nous sommes désolés que l'expérience n'ait pas répondu aux attentes. Si vous souhaitez partager plus de détails, cela nous aiderait à comprendre ce qui s'est passé.",
            'de' => 'Es tut uns leid, dass die Erfahrung nicht den Erwartungen entsprochen hat. Wenn Sie mehr Details teilen möchten, hilft uns das zu verstehen, was passiert ist.',
            'it' => "Ci dispiace che l'esperienza non sia stata all'altezza delle aspettative. Se vuoi condividere più dettagli, ci aiuterebbe a capire cosa è successo.",
            'pt' => 'Lamentamos que a experiência não tenha correspondido às expectativas. Se quiser partilhar mais detalhes, isso nos ajudará a entender o que aconteceu.',
            default => "We're sorry your experience did not meet expectations. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
        };
    }

    private function neutralDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Mulțumim pentru feedback. Îl apreciem.',
            default => 'Thank you for the feedback. We appreciate it.',
        };
    }

    private function playfulPositiveDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Mulțumim pentru recenzia amuzantă. Ne bucurăm că v-ați simțit bine.',
            default => "Thanks for the fun review. We're glad you had a good time.",
        };
    }

    private function looksPlayful(string $reviewText): bool
    {
        $text = mb_strtolower($reviewText);

        return str_contains($text, 'nice and wet')
            || str_contains($text, 'fun review')
            || str_contains($text, 'lol');
    }

    /**
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $allDetails
     */
    private function positiveDraft(ReviewReplyGenerationInput $input, ?string $businessName, ?string $city, array $positiveDetails, array $allDetails, int $variant, string $language): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyPositiveDraft($businessName, $variant, $language);
        }

        $details = array_slice($positiveDetails !== [] ? $positiveDetails : $allDetails, 0, 2);
        $detailText = $this->joinDetails($details, $this->conjunction($language));
        $businessPhrase = $businessName !== null ? $this->ofBusiness($businessName, $language) : null;
        $cityPhrase = $city !== null ? $this->cityPhrase($city, $language) : null;

        return match ($language) {
            'ro' => match (true) {
                $businessPhrase !== null && $detailText !== null && $cityPhrase !== null => "Mulțumim mult pentru recenzie! Ne bucurăm că {$detailText}{$businessPhrase} a făcut {$cityPhrase} și mai plăcută.",
                $businessPhrase !== null && $detailText !== null && $variant === 0 => "Mulțumim pentru recenzia frumoasă! Ne bucurăm că {$detailText}{$businessPhrase} v-a plăcut.",
                $businessName !== null && $cityPhrase !== null => "Mulțumim pentru recenzie! Ne bucurăm că vizita la {$businessName} a făcut {$cityPhrase} mai frumoasă.",
                $detailText !== null => "Mulțumim pentru recenzie! Ne bucurăm că {$detailText} v-a plăcut.",
                $businessName !== null => "Mulțumim pentru recenzia despre {$businessName}.",
                default => 'Mulțumim pentru recenzie și pentru cuvintele frumoase.',
            },
            'es' => match (true) {
                $businessName !== null && $detailText !== null => "¡Muchas gracias! Nos alegra saber que disfrutaste {$this->withArticle($detailText, $language)} en {$businessName}.",
                $detailText !== null => "¡Muchas gracias! Nos alegra saber que disfrutaste {$this->withArticle($detailText, $language)}.",
                $businessName !== null => "¡Muchas gracias por tu reseña sobre {$businessName}!",
                default => '¡Muchas gracias por tu reseña!',
            },
            'fr' => match (true) {
                $businessName !== null && $detailText !== null => "Merci beaucoup. Nous sommes ravis que {$this->withArticle($detailText, $language)} chez {$businessName} vous ait plu.",
                $detailText !== null => "Merci beaucoup. Nous sommes ravis que {$this->withArticle($detailText, $language)} vous ait plu.",
                $businessName !== null => "Merci beaucoup pour votre avis sur {$businessName}.",
                default => 'Merci beaucoup pour votre avis.',
            },
            'de' => match (true) {
                $businessName !== null && $detailText !== null => "Vielen Dank. Es freut uns, dass {$this->withArticle($detailText, $language)} bei {$businessName} positiv aufgefallen ist.",
                $detailText !== null => "Vielen Dank. Es freut uns, dass {$this->withArticle($detailText, $language)} positiv aufgefallen ist.",
                $businessName !== null => "Vielen Dank für Ihre Bewertung zu {$businessName}.",
                default => 'Vielen Dank für Ihre Bewertung.',
            },
            'it' => match (true) {
                $businessName !== null && $detailText !== null => "Grazie mille. Ci fa piacere sapere che {$this->withArticle($detailText, $language)} di {$businessName} ti sia piaciut{$this->itSuffix($detailText)}.",
                $detailText !== null => "Grazie mille. Ci fa piacere sapere che {$this->withArticle($detailText, $language)} ti sia piaciut{$this->itSuffix($detailText)}.",
                $businessName !== null => "Grazie mille per la tua recensione su {$businessName}.",
                default => 'Grazie mille per la tua recensione.',
            },
            'pt' => match (true) {
                $businessName !== null && $detailText !== null => "Muito obrigado. Ficamos felizes em saber que {$this->withArticle($detailText, $language)} em {$businessName} se destacou.",
                $detailText !== null => "Muito obrigado. Ficamos felizes em saber que {$this->withArticle($detailText, $language)} se destacou.",
                $businessName !== null => "Muito obrigado pela avaliação de {$businessName}.",
                default => 'Muito obrigado pela avaliação.',
            },
            default => match (true) {
                $businessName !== null && $detailText !== null && $cityPhrase !== null => "Thank you for the kind review. We are glad the {$detailText}{$businessPhrase} helped make {$cityPhrase} even better.",
                $businessName !== null && $detailText !== null => "Thank you for the kind review of {$businessName}. We are glad the {$detailText} stood out.",
                $detailText !== null => "Thank you for the kind review. We are glad the {$detailText} stood out.",
                $businessName !== null => "Thank you for the kind review of {$businessName}.",
                default => 'Thank you for the kind review.',
            },
        };
    }

    /**
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $negativeDetails
     * @param  array<int, string>  $allDetails
     */
    private function negativeDraft(ReviewReplyGenerationInput $input, ?string $businessName, ?string $city, array $positiveDetails, array $negativeDetails, array $allDetails, int $variant, string $language): string
    {
        if (! $input->hasWrittenReview) {
            return $this->ratingOnlyNegativeDraft($businessName, $variant, $language);
        }

        $negativeDetail = $negativeDetails[0] ?? $allDetails[0] ?? null;
        $positiveDetail = $positiveDetails[0] ?? null;
        $isMixed = $positiveDetail !== null && $negativeDetail !== null && $positiveDetail !== $negativeDetail && (int) ($input->rating ?? 0) >= 3;

        if ($isMixed) {
            return match ($language) {
                'ro' => "Mulțumim că ați menționat {$positiveDetail}. Ne pare rău că {$negativeDetail} nu a fost la același nivel. Dacă doriți, ne puteți trimite mai multe detalii.",
                'es' => "Gracias por mencionar {$positiveDetail}. Lamentamos que {$negativeDetail} no haya estado al mismo nivel. Si quieres, puedes compartirnos más detalles.",
                'fr' => "Merci d'avoir mentionné {$positiveDetail}. Nous sommes désolés que {$negativeDetail} n'ait pas été au même niveau. Si vous le souhaitez, vous pouvez nous donner plus de détails.",
                'de' => "Vielen Dank, dass Sie {$positiveDetail} erwähnt haben. Es tut uns leid, dass {$negativeDetail} nicht auf demselben Niveau war. Wenn Sie möchten, teilen Sie uns gern mehr Details mit.",
                'it' => "Grazie per aver menzionato {$positiveDetail}. Ci dispiace che {$negativeDetail} non sia stato allo stesso livello. Se vuoi, puoi inviarci più dettagli.",
                'pt' => "Obrigado por mencionar {$positiveDetail}. Lamentamos que {$negativeDetail} não tenha estado no mesmo nível. Se quiser, pode nos enviar mais detalhes.",
                default => "Thank you for mentioning the {$positiveDetail}. We are sorry the {$negativeDetail} did not meet expectations. If you are open to it, please share a few more details with our team.",
            };
        }

        if ($negativeDetail !== null) {
            return match ($language) {
                'ro' => $businessName !== null && $city !== null && $variant === 0
                    ? "Vă mulțumim pentru feedback despre {$businessName}. Ne pare rău pentru {$negativeDetail}, mai ales în timpul vizitei în {$city}. Dacă doriți, ne puteți trimite mai multe detalii."
                    : ($businessName !== null
                        ? "Vă mulțumim pentru feedback despre {$businessName}. Ne pare rău pentru {$negativeDetail}. Dacă doriți, ne puteți trimite mai multe detalii."
                        : "Mulțumim pentru feedback. Ne pare rău pentru {$negativeDetail}. Dacă doriți, ne puteți trimite mai multe detalii."),
                'es' => $businessName !== null
                    ? "Gracias por compartir tus comentarios sobre {$businessName}. Lamentamos lo ocurrido con {$negativeDetail}. Si quieres, puedes enviarnos más detalles."
                    : "Gracias por compartir tus comentarios. Lamentamos lo ocurrido con {$negativeDetail}. Si quieres, puedes enviarnos más detalles.",
                'fr' => $businessName !== null
                    ? "Merci pour votre retour sur {$businessName}. Nous sommes désolés pour {$negativeDetail}. Si vous le souhaitez, vous pouvez nous partager plus de détails."
                    : "Merci pour votre retour. Nous sommes désolés pour {$negativeDetail}. Si vous le souhaitez, vous pouvez nous partager plus de détails.",
                'de' => $businessName !== null
                    ? "Vielen Dank für Ihr Feedback zu {$businessName}. Es tut uns leid wegen {$negativeDetail}. Wenn Sie möchten, teilen Sie uns gern mehr Details mit."
                    : "Vielen Dank für Ihr Feedback. Es tut uns leid wegen {$negativeDetail}. Wenn Sie möchten, teilen Sie uns gern mehr Details mit.",
                'it' => $businessName !== null
                    ? "Grazie per il feedback su {$businessName}. Ci dispiace per {$negativeDetail}. Se vuoi, puoi inviarci qualche dettaglio in più."
                    : "Grazie per il feedback. Ci dispiace per {$negativeDetail}. Se vuoi, puoi inviarci qualche dettaglio in più.",
                'pt' => $businessName !== null
                    ? "Obrigado pelo feedback sobre {$businessName}. Lamentamos o problema com {$negativeDetail}. Se quiser, pode nos enviar mais detalhes."
                    : "Obrigado pelo feedback. Lamentamos o problema com {$negativeDetail}. Se quiser, pode nos enviar mais detalhes.",
                default => $businessName !== null
                    ? "Thank you for sharing this feedback about {$businessName}. We are sorry the {$negativeDetail} missed the mark. If you are open to it, please share a few more details with our team."
                    : "Thank you for sharing this feedback. We are sorry the {$negativeDetail} missed the mark. If you are open to it, please share a few more details with our team.",
            };
        }

        return $this->ratingOnlyNegativeDraft($businessName, $variant, $language);
    }

    private function followUpDraft(ReviewReplyGenerationInput $input, ?string $businessName, int $variant, string $language): string
    {
        if ($input->hasWrittenReview) {
            return $this->negativeDraft($input, $businessName, null, [], [], $this->cleanDetails($input->supportedDetails), $variant, $language);
        }

        return $this->ratingOnlyNegativeDraft($businessName, $variant, $language);
    }

    private function ratingOnlyPositiveDraft(?string $businessName, int $variant, string $language): string
    {
        return match ($language) {
            'ro' => $businessName !== null && $variant === 0
                ? "Mulțumim pentru evaluarea de 5 stele. Apreciem sprijinul acordat pentru {$businessName}."
                : 'Mulțumim pentru evaluarea de 5 stele.',
            'es' => $businessName !== null && $variant === 0
                ? "Gracias por la calificación de 5 estrellas. Agradecemos tu apoyo a {$businessName}."
                : 'Gracias por la calificación de 5 estrellas.',
            'fr' => $businessName !== null && $variant === 0
                ? "Merci pour cette note de 5 étoiles. Nous apprécions votre soutien à {$businessName}."
                : 'Merci pour cette note de 5 étoiles.',
            'de' => $businessName !== null && $variant === 0
                ? "Vielen Dank für die 5-Sterne-Bewertung. Wir schätzen Ihre Unterstützung für {$businessName}."
                : 'Vielen Dank für die 5-Sterne-Bewertung.',
            'it' => $businessName !== null && $variant === 0
                ? "Grazie per la valutazione di 5 stelle. Apprezziamo il tuo supporto a {$businessName}."
                : 'Grazie per la valutazione di 5 stelle.',
            'pt' => $businessName !== null && $variant === 0
                ? "Obrigado pela avaliação de 5 estrelas. Agradecemos o seu apoio a {$businessName}."
                : 'Obrigado pela avaliação de 5 estrelas.',
            default => $businessName !== null && $variant === 0
                ? "Thank you for the 5-star rating. We appreciate your support of {$businessName}."
                : 'Thank you for the 5-star rating.',
        };
    }

    private function ratingOnlyNegativeDraft(?string $businessName, int $variant, string $language): string
    {
        return match ($language) {
            'ro' => $businessName !== null && $variant === 0
                ? "Ne pare rău că vizita la {$businessName} nu s-a ridicat la nivelul așteptărilor. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem ce s-a întâmplat."
                : 'Ne pare rău că vizita nu s-a ridicat la nivelul așteptărilor. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem ce s-a întâmplat.',
            'es' => $businessName !== null && $variant === 0
                ? "Lamentamos que tu visita a {$businessName} no haya cumplido con las expectativas. Si quieres compartir más detalles, nos ayudaría a entender lo ocurrido."
                : 'Lamentamos que tu visita no haya cumplido con las expectativas. Si quieres compartir más detalles, nos ayudaría a entender lo ocurrido.',
            'fr' => $businessName !== null && $variant === 0
                ? "Nous sommes désolés que votre visite chez {$businessName} n'ait pas répondu aux attentes. Si vous souhaitez partager plus de détails, cela nous aiderait à comprendre ce qui s'est passé."
                : "Nous sommes désolés que votre visite n'ait pas répondu aux attentes. Si vous souhaitez partager plus de détails, cela nous aiderait à comprendre ce qui s'est passé.",
            'de' => $businessName !== null && $variant === 0
                ? "Es tut uns leid, dass Ihr Besuch bei {$businessName} nicht den Erwartungen entsprochen hat. Wenn Sie mehr Details teilen möchten, hilft uns das zu verstehen, was passiert ist."
                : 'Es tut uns leid, dass Ihr Besuch nicht den Erwartungen entsprochen hat. Wenn Sie mehr Details teilen möchten, hilft uns das zu verstehen, was passiert ist.',
            'it' => $businessName !== null && $variant === 0
                ? "Ci dispiace che la visita da {$businessName} non sia stata all'altezza delle aspettative. Se vuoi condividere più dettagli, ci aiuterà a capire cosa è successo."
                : "Ci dispiace che la visita non sia stata all'altezza delle aspettative. Se vuoi condividere più dettagli, ci aiuterà a capire cosa è successo.",
            'pt' => $businessName !== null && $variant === 0
                ? "Lamentamos que a sua visita a {$businessName} não tenha correspondido às expectativas. Se quiser partilhar mais detalhes, isso nos ajudará a entender o que aconteceu."
                : 'Lamentamos que a sua visita não tenha correspondido às expectativas. Se quiser partilhar mais detalhes, isso nos ajudará a entender o que aconteceu.',
            default => $businessName !== null && $variant === 0
                ? "We're sorry your visit to {$businessName} did not meet expectations. If you're open to sharing more details, we'd appreciate the chance to understand what happened."
                : "We're sorry your visit did not meet expectations. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
        };
    }

    private function deescalateDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Vă mulțumim că ne-ați semnalat acest lucru. Ne pare rău pentru situația descrisă. Echipa potrivită poate analiza mesajul și continua discuția pe canalul adecvat.',
            'es' => 'Gracias por compartir esto con nosotros. Lamentamos la situación descrita. El equipo adecuado puede revisarlo con calma y continuar la conversación por el canal adecuado.',
            'fr' => "Merci d'avoir partagé cela avec nous. Nous sommes désolés pour la situation décrite. L'équipe concernée peut l'examiner avec attention par le canal approprié.",
            'de' => 'Vielen Dank, dass Sie uns darauf hingewiesen haben. Es tut uns leid für die geschilderte Situation. Das zuständige Team kann dies über den passenden Kanal sorgfältig prüfen.',
            'it' => 'Grazie per aver condiviso questo con noi. Ci dispiace per la situazione descritta. Il team competente può esaminarla con attenzione attraverso il canale più adatto.',
            'pt' => 'Obrigado por compartilhar isso conosco. Lamentamos a situação descrita. A equipa responsável pode analisar o caso com atenção pelo canal adequado.',
            default => 'Thank you for bringing this to our attention. We are sorry for what you described. The right team can review it carefully through the appropriate channel.',
        };
    }

    private function ownerRepliedDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Vă mulțumim încă o dată pentru feedback. Echipa noastră a răspuns deja și apreciază ocazia de a continua discuția.',
            'es' => 'Gracias nuevamente por tus comentarios. Nuestro equipo ya respondió y agradece la oportunidad de continuar la conversación.',
            'fr' => "Merci encore pour votre retour. Notre équipe a déjà répondu et apprécie la possibilité de poursuivre l'échange.",
            'de' => 'Vielen Dank nochmals für Ihr Feedback. Unser Team hat bereits geantwortet und schätzt die Möglichkeit, den Austausch fortzusetzen.',
            'it' => 'Grazie ancora per il tuo feedback. Il nostro team ha già risposto e apprezza la possibilità di continuare il confronto.',
            'pt' => 'Obrigado novamente pelo feedback. A nossa equipa já respondeu e agradece a oportunidade de continuar a conversa.',
            default => 'Thank you again for sharing your feedback. Our team has already responded and appreciates the opportunity to follow up.',
        };
    }

    private function genericThanksDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Vă mulțumim că v-ați făcut timp să ne scrieți.',
            'es' => 'Gracias por tomarte el tiempo de compartir tus comentarios.',
            'fr' => 'Merci d’avoir pris le temps de partager votre avis.',
            'de' => 'Vielen Dank, dass Sie sich die Zeit für Ihr Feedback genommen haben.',
            'it' => 'Grazie per aver dedicato del tempo a condividere il tuo feedback.',
            'pt' => 'Obrigado por dedicar tempo para partilhar o seu feedback.',
            default => 'Thank you for taking the time to share your feedback.',
        };
    }

    private function languageCode(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? $input->originalLanguage ?? 'en'));

        return match (true) {
            str_starts_with($language, 'ro') => 'ro',
            str_starts_with($language, 'es') => 'es',
            str_starts_with($language, 'fr') => 'fr',
            str_starts_with($language, 'de') => 'de',
            str_starts_with($language, 'it') => 'it',
            str_starts_with($language, 'pt') => 'pt',
            default => 'en',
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

    private function conjunction(string $language): string
    {
        return match ($language) {
            'ro' => 'și',
            'es' => 'y',
            'fr' => 'et',
            'de' => 'und',
            'it' => 'e',
            'pt' => 'e',
            default => 'and',
        };
    }

    private function ofBusiness(string $businessName, string $language): string
    {
        return match ($language) {
            'ro' => " de la {$businessName}",
            default => " at {$businessName}",
        };
    }

    private function cityPhrase(string $city, string $language): string
    {
        return match ($language) {
            'ro' => "vizita în {$city}",
            default => "your visit to {$city}",
        };
    }

    private function withArticle(string $detailText, string $language): string
    {
        return match ($language) {
            'es' => "la {$detailText}",
            'fr' => "le {$detailText}",
            'de' => "das {$detailText}",
            'it' => "il {$detailText}",
            'pt' => "o {$detailText}",
            default => $detailText,
        };
    }

    private function itSuffix(string $detailText): string
    {
        return str_ends_with(mb_strtolower($detailText), 'a') ? 'a' : 'o';
    }
}
