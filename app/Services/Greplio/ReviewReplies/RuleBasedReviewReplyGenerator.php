<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;

class RuleBasedReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    public function providerSlug(): string
    {
        return 'rule_based';
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        $language = $this->languageCode($input);
        $rating = (int) ($input->rating ?? 0);
        $hasText = filled($input->textUsedForReply ?: $input->reviewText);
        $contactEmail = $input->publicContactMethod;

        $draft = $this->buildDraft($language, $rating, $hasText, $contactEmail, $input->requiresHumanEscalation);

        return new ReviewReplyGenerationResult(
            draftText: $draft,
            provider: $this->providerSlug(),
            model: null,
            promptVersion: 'simple-v1',
            safetyFlags: ['deterministic_template'],
            metadata: [
                'template_strategy' => $hasText ? 'text_review' : 'rating_only',
            ],
        );
    }

    private function buildDraft(string $lang, int $rating, bool $hasText, ?string $contactEmail, bool $seriousHolding): string
    {
        $contact = $this->contactPhrase($lang, $contactEmail);

        if ($seriousHolding) {
            return $this->seriousHoldingFallback($lang, $contact);
        }

        if (! $hasText && $rating >= 4) {
            return $this->ratingOnlyPositiveFallback($lang);
        }

        if (! $hasText && $rating <= 3) {
            return $this->ratingOnlyConcernFallback($lang, $contact);
        }

        if ($rating <= 3) {
            return $this->negativeFallback($lang, $contact);
        }

        return $this->positiveFallback($lang);
    }

    private function ratingOnlyPositiveFallback(string $lang): string
    {
        return match ($lang) {
            'ro' => 'Vă mulțumim pentru evaluare. Apreciem sprijinul dumneavoastră.',
            'es' => 'Gracias por la calificación. Apreciamos su apoyo.',
            'fr' => 'Merci pour cette note. Nous apprécions votre soutien.',
            'de' => 'Vielen Dank für die Bewertung. Wir schätzen Ihre Unterstützung.',
            'it' => 'Grazie per la valutazione. Apprezziamo il tuo supporto.',
            'pt' => 'Obrigado pela avaliação. Agradecemos o seu apoio.',
            default => 'Thank you for the rating. We truly appreciate your support.',
        };
    }

    private function ratingOnlyConcernFallback(string $lang, string $contact): string
    {
        return match ($lang) {
            'ro' => "Vă mulțumim pentru evaluare. Ne pare rău că nu am fost la înălțime. {$contact}",
            'es' => "Gracias por la calificación. Lamentamos no haber estado a la altura. {$contact}",
            'fr' => "Merci pour cette note. Nous sommes désolés de ne pas avoir été à la hauteur. {$contact}",
            'de' => "Vielen Dank für die Bewertung. Es tut uns leid, dass wir nicht überzeugen konnten. {$contact}",
            'it' => "Grazie per la valutazione. Ci dispiace di non essere stati all'altezza. {$contact}",
            'pt' => "Obrigado pela avaliação. Lamentamos não ter estado à altura. {$contact}",
            default => "Thank you for the rating. We're sorry we fell short. {$contact}",
        };
    }

    private function negativeFallback(string $lang, string $contact): string
    {
        return match ($lang) {
            'ro' => "Vă mulțumim pentru feedback. Ne pare rău că experiența nu s-a ridicat la nivelul așteptărilor și luăm în serios această sesizare. {$contact}",
            'es' => "Gracias por compartir sus comentarios. Lamentamos que la experiencia no haya cumplido con las expectativas y tomamos esta inquietud en serio. {$contact}",
            'fr' => "Merci pour votre retour. Nous sommes désolés que l'expérience n'ait pas répondu aux attentes et nous prenons cette préoccupation au sérieux. {$contact}",
            'de' => "Vielen Dank für Ihr Feedback. Es tut uns leid, dass die Erfahrung nicht den Erwartungen entsprochen hat, und wir nehmen dieses Anliegen ernst. {$contact}",
            'it' => "Grazie per il feedback. Ci dispiace che l'esperienza non sia stata all'altezza delle aspettative e prendiamo sul serio questa segnalazione. {$contact}",
            'pt' => "Obrigado pelo feedback. Lamentamos que a experiência não tenha correspondido às expectativas e levamos esta preocupação a sério. {$contact}",
            default => "Thank you for sharing your feedback. We're sorry your experience did not meet the standard we aim to provide, and we take concerns like this seriously. {$contact}",
        };
    }

    private function positiveFallback(string $lang): string
    {
        return match ($lang) {
            'ro' => 'Vă mulțumim pentru feedback-ul minunat. Sperăm să vă revedem curând.',
            'es' => 'Gracias por sus maravillosos comentarios. Esperamos darle la bienvenida de nuevo pronto.',
            'fr' => 'Merci pour ce merveilleux retour. Nous espérons vous accueillir à nouveau bientôt.',
            'de' => 'Vielen Dank für das wunderbare Feedback. Wir hoffen, Sie bald wieder begrüßen zu dürfen.',
            'it' => 'Grazie per il meraviglioso feedback. Speriamo di darti il benvenuto di nuovo presto.',
            'pt' => 'Obrigado pelo feedback maravilhoso. Esperamos recebê-lo novamente em breve.',
            default => 'Thank you for the wonderful feedback. We hope to welcome you back soon.',
        };
    }

    private function seriousHoldingFallback(string $lang, string $contact): string
    {
        return match ($lang) {
            'ro' => "Vă mulțumim că ne-ați adus acest lucru la cunoștință. Luăm în serios situația descrisă. {$contact}",
            'es' => "Gracias por informarnos sobre esto. Tomamos en serio la situación descrita. {$contact}",
            'fr' => "Merci de nous avoir informés de cette situation. Nous prenons au sérieux ce qui a été décrit. {$contact}",
            'de' => "Vielen Dank, dass Sie uns darauf aufmerksam gemacht haben. Wir nehmen die beschriebene Situation ernst. {$contact}",
            'it' => "Grazie per averci informato. Prendiamo sul serio la situazione descritta. {$contact}",
            'pt' => "Obrigado por nos informar. Levamos a sério a situação descrita. {$contact}",
            default => "Thank you for bringing this to our attention. We take the situation described seriously. {$contact}",
        };
    }

    private function contactPhrase(string $lang, ?string $email): string
    {
        if (filled($email)) {
            return match ($lang) {
                'ro' => "Vă rugăm să ne contactați la {$email} pentru a discuta direct.",
                'es' => "Por favor, contáctenos en {$email} para hablar directamente.",
                'fr' => "Veuillez nous contacter à {$email} pour en discuter directement.",
                'de' => "Bitte kontaktieren Sie uns unter {$email}, um direkt zu sprechen.",
                'it' => "Contattaci a {$email} per parlarne direttamente.",
                'pt' => "Entre em contacto connosco em {$email} para falar diretamente.",
                default => "Please contact us at {$email} to follow up directly.",
            };
        }

        return match ($lang) {
            'ro' => 'Vă rugăm să contactați echipa noastră de management pentru a discuta direct.',
            'es' => 'Por favor, contacte a nuestro equipo de gestión para hablar directamente.',
            'fr' => 'Veuillez contacter notre équipe de direction pour en discuter directement.',
            'de' => 'Bitte kontaktieren Sie unser Management-Team, um direkt zu sprechen.',
            'it' => 'Contatta il nostro team di gestione per parlarne direttamente.',
            'pt' => 'Entre em contacto com a nossa equipa de gestão para falar diretamente.',
            default => 'Please contact our management team directly so we can follow up.',
        };
    }

    private function languageCode(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? 'en'));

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
