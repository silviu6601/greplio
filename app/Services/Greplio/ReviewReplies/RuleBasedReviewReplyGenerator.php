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
        $language = $this->languageCode($input);
        $rating = (int) ($input->rating ?? 0);

        if (! $input->hasWrittenReview) {
            $draft = $this->ratingOnlyDraft($rating, $language);
        } elseif ($input->reviewMode === 'mixed_written') {
            $draft = $this->mixedWrittenDraft($language);
        } elseif ($input->reviewMode === 'positive_written' || $rating >= 4) {
            $draft = $this->positiveWrittenDraft($language);
        } else {
            $draft = $this->negativeWrittenDraft($language);
        }

        return new ReviewReplyGenerationResult(
            draftText: $draft,
            provider: $this->providerSlug(),
            model: null,
            promptVersion: 'rule_based_v1',
            safetyFlags: ['deterministic_template'],
            metadata: [
                'template_strategy' => $input->replyStrategy,
                'fallback_template' => $input->hasWrittenReview ? $input->reviewMode : 'rating_only',
            ],
        );
    }

    private function positiveWrittenDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Mulțumim pentru feedback. Apreciem mult sprijinul dumneavoastră.',
            'es' => 'Gracias por compartir sus comentarios. Los apreciamos mucho.',
            'fr' => 'Merci pour votre avis. Nous l’apprécions beaucoup.',
            'de' => 'Vielen Dank für Ihr Feedback. Wir schätzen es sehr.',
            'it' => 'Grazie per aver condiviso il tuo feedback. Lo apprezziamo molto.',
            'pt' => 'Obrigado por compartilhar seu feedback. Agradecemos muito.',
            default => 'Thank you for sharing your feedback. We really appreciate it.',
        };
    }

    private function negativeWrittenDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Mulțumim pentru feedback. Ne pare rău că experiența nu s-a ridicat la nivelul așteptărilor și am aprecia ocazia să înțelegem mai bine ce s-a întâmplat.',
            'es' => 'Gracias por compartir estos comentarios. Lamentamos que la experiencia no haya cumplido con las expectativas y agradeceríamos la oportunidad de revisarlo directamente.',
            'fr' => 'Merci pour votre retour. Nous sommes désolés que l’expérience n’ait pas répondu aux attentes et apprécierions l’occasion de l’examiner directement.',
            'de' => 'Vielen Dank für Ihr Feedback. Es tut uns leid, dass die Erfahrung nicht den Erwartungen entsprochen hat, und wir würden dies gern direkt prüfen.',
            'it' => "Grazie per il feedback. Ci dispiace che l'esperienza non sia stata all'altezza delle aspettative e apprezzeremmo l'occasione di verificarla direttamente.",
            'pt' => 'Obrigado pelo feedback. Lamentamos que a experiência não tenha correspondido às expectativas e gostaríamos de analisar o ocorrido diretamente.',
            default => "Thank you for sharing this feedback. We're sorry the experience did not meet expectations and would appreciate the chance to review it directly.",
        };
    }

    private function mixedWrittenDraft(string $language): string
    {
        return match ($language) {
            'ro' => 'Mulțumim pentru feedback. Ne bucurăm că au existat părți ale vizitei care v-au plăcut și ne pare rău că alte părți nu s-au ridicat la nivelul așteptărilor.',
            'es' => 'Gracias por compartir estos comentarios. Nos alegra que hubiera partes de la visita que disfrutó y lamentamos que otras no estuvieran a la altura.',
            'fr' => 'Merci pour votre retour. Nous sommes heureux que certaines parties de la visite vous aient plu et désolés que d’autres aient été décevantes.',
            'de' => 'Vielen Dank für Ihr Feedback. Es freut uns, dass Ihnen Teile des Besuchs gefallen haben, und es tut uns leid, dass andere Teile nicht überzeugt haben.',
            'it' => 'Grazie per aver condiviso questo feedback. Siamo felici che alcune parti della visita siano state positive e ci dispiace che altre non siano state all’altezza.',
            'pt' => 'Obrigado por compartilhar este feedback. Ficamos felizes que algumas partes da visita tenham agradado e lamentamos que outras tenham ficado abaixo das expectativas.',
            default => "Thank you for sharing this feedback. We're glad there were parts of the visit you enjoyed, and we're sorry other parts fell short.",
        };
    }

    private function ratingOnlyDraft(int $rating, string $language): string
    {
        if ($rating >= 5) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluarea de 5 stele. Apreciem mult sprijinul dumneavoastră.',
                'es' => 'Gracias por la calificación de 5 estrellas. Agradecemos mucho su apoyo.',
                'fr' => 'Merci pour cette note de 5 étoiles. Nous apprécions beaucoup votre soutien.',
                'de' => 'Vielen Dank für die 5-Sterne-Bewertung. Wir wissen Ihre Unterstützung sehr zu schätzen.',
                'it' => 'Grazie per la valutazione di 5 stelle. Apprezziamo molto il tuo supporto.',
                'pt' => 'Obrigado pela avaliação de 5 estrelas. Agradecemos muito o seu apoio.',
                default => 'Thank you for the 5-star rating. We really appreciate it.',
            };
        }

        if ($rating === 4) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluarea de 4 stele. Apreciem feedbackul dumneavoastră.',
                'es' => 'Gracias por la calificación de 4 estrellas. Agradecemos sus comentarios.',
                'fr' => 'Merci pour cette note de 4 étoiles. Nous apprécions votre retour.',
                'de' => 'Vielen Dank für die 4-Sterne-Bewertung. Wir schätzen Ihr Feedback.',
                'it' => 'Grazie per la valutazione di 4 stelle. Apprezziamo il tuo feedback.',
                'pt' => 'Obrigado pela avaliação de 4 estrelas. Agradecemos o seu feedback.',
                default => 'Thank you for the 4-star rating. We appreciate your feedback.',
            };
        }

        if ($rating === 3) {
            return match ($language) {
                'ro' => 'Mulțumim pentru evaluare. Apreciem feedbackul dumneavoastră.',
                'es' => 'Gracias por la calificación. Agradecemos sus comentarios.',
                'fr' => 'Merci pour cette note. Nous apprécions votre retour.',
                'de' => 'Vielen Dank für die Bewertung. Wir schätzen Ihr Feedback.',
                'it' => 'Grazie per la valutazione. Apprezziamo il tuo feedback.',
                'pt' => 'Obrigado pela avaliação. Agradecemos o seu feedback.',
                default => "Thank you for the rating. If you're open to sharing more, we'd appreciate the chance to learn what could have been better.",
            };
        }

        return match ($language) {
            'ro' => 'Mulțumim pentru feedback. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem mai bine ce s-a întâmplat.',
            'es' => 'Gracias por sus comentarios. Si desea compartir más detalles, agradeceríamos la oportunidad de entender mejor lo ocurrido.',
            'fr' => 'Merci pour votre retour. Si vous souhaitez partager plus de détails, nous apprécierions l’occasion de mieux comprendre ce qui s’est passé.',
            'de' => 'Vielen Dank für Ihr Feedback. Wenn Sie weitere Details teilen möchten, würden wir gern besser verstehen, was passiert ist.',
            'it' => 'Grazie per il feedback. Se vuoi condividere più dettagli, apprezzeremmo l’occasione di capire meglio cosa è successo.',
            'pt' => 'Obrigado pelo feedback. Se quiser compartilhar mais detalhes, agradeceríamos a oportunidade de entender melhor o que aconteceu.',
            default => "Thank you for the rating. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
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
}
