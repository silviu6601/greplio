<?php

namespace App\Services\Greplio\ReviewReplies\V2;

class ReviewReplyFallbackFactoryV2
{
    public function build(ReviewReplyStrategyV2 $strategy, string $language, ?string $contactEmail = null, ?string $contactPhone = null, ?string $contactLabel = null): string
    {
        $lang = $this->normalizeLanguage($language);
        $contactLabel = $contactLabel ?: 'management team';

        return match ($strategy->intent) {
            ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION => $this->negativeResolutionFallback($lang, $contactEmail, $contactPhone, $contactLabel),
            ReviewReplyStrategyV2::INTENT_MIXED_ACCOUNTABILITY => $this->mixedAccountabilityFallback($lang, $strategy->safePositiveHighlights, $contactEmail, $contactPhone, $contactLabel),
            ReviewReplyStrategyV2::INTENT_POSITIVE_THANKS => $this->positiveThanksFallback($lang, $strategy->safePositiveHighlights),
            ReviewReplyStrategyV2::INTENT_RATING_ONLY_POSITIVE => $this->ratingOnlyPositiveFallback($lang),
            ReviewReplyStrategyV2::INTENT_RATING_ONLY_CONCERN => $this->ratingOnlyConcernFallback($lang, $contactEmail, $contactPhone, $contactLabel),
            ReviewReplyStrategyV2::INTENT_SERIOUS_HOLDING => $this->seriousHoldingFallback($lang, $contactEmail, $contactPhone, $contactLabel),
            default => $this->negativeResolutionFallback($lang, $contactEmail, $contactPhone, $contactLabel),
        };
    }

    private function negativeResolutionFallback(string $lang, ?string $email, ?string $phone, ?string $label): string
    {
        $contact = $this->contactPhrase($lang, $email, $phone, $label);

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

    /**
     * @param  array<int, string>  $positiveHighlights
     */
    private function mixedAccountabilityFallback(string $lang, array $positiveHighlights, ?string $email, ?string $phone, ?string $label): string
    {
        $highlight = $positiveHighlights !== [] ? ' '.$this->positiveMention($lang, $positiveHighlights[0]) : '';
        $contact = $this->contactPhrase($lang, $email, $phone, $label);

        return match ($lang) {
            'ro' => "Vă mulțumim pentru feedback.{$highlight} Ne pare rău că alte aspecte nu s-au ridicat la nivelul așteptărilor. {$contact}",
            'es' => "Gracias por sus comentarios.{$highlight} Lamentamos que otros aspectos no hayan estado a la altura. {$contact}",
            'fr' => "Merci pour votre retour.{$highlight} Nous sommes désolés que d'autres aspects n'aient pas été à la hauteur. {$contact}",
            'de' => "Vielen Dank für Ihr Feedback.{$highlight} Es tut uns leid, dass andere Aspekte nicht überzeugt haben. {$contact}",
            'it' => "Grazie per il feedback.{$highlight} Ci dispiace che altri aspetti non siano stati all'altezza. {$contact}",
            'pt' => "Obrigado pelo feedback.{$highlight} Lamentamos que outros aspetos não tenham estado à altura. {$contact}",
            default => "Thank you for sharing your feedback.{$highlight} We're sorry other parts fell short. {$contact}",
        };
    }

    /**
     * @param  array<int, string>  $positiveHighlights
     */
    private function positiveThanksFallback(string $lang, array $positiveHighlights): string
    {
        $highlight = $positiveHighlights !== [] ? ' '.$this->positiveMention($lang, $positiveHighlights[0]) : '';

        return match ($lang) {
            'ro' => "Vă mulțumim pentru feedback-ul minunat.{$highlight} Sperăm să vă revedem curând.",
            'es' => "Gracias por sus maravillosos comentarios.{$highlight} Esperamos darle la bienvenida de nuevo pronto.",
            'fr' => "Merci pour ce merveilleux retour.{$highlight} Nous espérons vous accueillir à nouveau bientôt.",
            'de' => "Vielen Dank für das wunderbare Feedback.{$highlight} Wir hoffen, Sie bald wieder begrüßen zu dürfen.",
            'it' => "Grazie per il meraviglioso feedback.{$highlight} Speriamo di darti il benvenuto di nuovo presto.",
            'pt' => "Obrigado pelo feedback maravilhoso.{$highlight} Esperamos recebê-lo novamente em breve.",
            default => "Thank you for the wonderful feedback.{$highlight} We hope to welcome you back soon.",
        };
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

    private function ratingOnlyConcernFallback(string $lang, ?string $email, ?string $phone, ?string $label): string
    {
        $contact = $this->contactPhrase($lang, $email, $phone, $label);

        return match ($lang) {
            'ro' => "Vă mulțumim pentru evaluare. Ne pare rău că nu am fost la înălțime și am aprecia ocazia să aflăm mai multe. {$contact}",
            'es' => "Gracias por la calificación. Lamentamos no haber estado a la altura y agradeceríamos la oportunidad de saber más. {$contact}",
            'fr' => "Merci pour cette note. Nous sommes désolés de ne pas avoir été à la hauteur et apprécierions l'occasion d'en savoir plus. {$contact}",
            'de' => "Vielen Dank für die Bewertung. Es tut uns leid, dass wir nicht überzeugen konnten, und wir würden gern mehr erfahren. {$contact}",
            'it' => "Grazie per la valutazione. Ci dispiace di non essere stati all'altezza e apprezzeremmo l'occasione di saperne di più. {$contact}",
            'pt' => "Obrigado pela avaliação. Lamentamos não ter estado à altura e gostaríamos de saber mais. {$contact}",
            default => "Thank you for the rating. We're sorry we fell short and would appreciate the chance to learn more. {$contact}",
        };
    }

    private function seriousHoldingFallback(string $lang, ?string $email, ?string $phone, ?string $label): string
    {
        $contact = $this->contactPhrase($lang, $email, $phone, $label);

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

    private function positiveMention(string $lang, string $highlight): string
    {
        $hl = mb_strtolower($highlight);

        return match ($lang) {
            'ro' => " Ne bucurăm că v-a plăcut {$hl}.",
            'es' => " Nos alegra que haya disfrutado {$hl}.",
            'fr' => " Nous sommes heureux que vous ayez apprécié {$hl}.",
            'de' => " Es freut uns, dass Ihnen {$hl} gefallen hat.",
            'it' => " Siamo felici che {$hl} ti sia piaciuto.",
            'pt' => " Ficamos felizes por ter gostado {$hl}.",
            default => " We're glad you enjoyed {$hl}.",
        };
    }

    private function contactPhrase(string $lang, ?string $email, ?string $phone, ?string $label): string
    {
        $label = $label ?: 'management team';

        if (filled($email)) {
            return match ($lang) {
                'ro' => "Vă rugăm să contactați {$label} la {$email} pentru a discuta direct.",
                'es' => "Por favor, contacte a {$label} en {$email} para hablar directamente.",
                'fr' => "Veuillez contacter {$label} à {$email} pour en discuter directement.",
                'de' => "Bitte kontaktieren Sie {$label} unter {$email}, um direkt zu sprechen.",
                'it' => "Contatta {$label} a {$email} per parlarne direttamente.",
                'pt' => "Entre em contacto com {$label} em {$email} para falar diretamente.",
                default => "Please contact our {$label} at {$email} to follow up directly.",
            };
        }

        if (filled($phone)) {
            return match ($lang) {
                'ro' => "Vă rugăm să contactați {$label} la {$phone} pentru a discuta direct.",
                'es' => "Por favor, contacte a {$label} al {$phone} para hablar directamente.",
                'fr' => "Veuillez contacter {$label} au {$phone} pour en discuter directement.",
                'de' => "Bitte kontaktieren Sie {$label} unter {$phone}, um direkt zu sprechen.",
                'it' => "Contatta {$label} al {$phone} per parlarne direttamente.",
                'pt' => "Entre em contacto com {$label} através de {$phone} para falar diretamente.",
                default => "Please contact our {$label} at {$phone} to follow up directly.",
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

    private function normalizeLanguage(string $language): string
    {
        $lang = strtolower($language);

        return match (true) {
            str_starts_with($lang, 'ro') => 'ro',
            str_starts_with($lang, 'es') => 'es',
            str_starts_with($lang, 'fr') => 'fr',
            str_starts_with($lang, 'de') => 'de',
            str_starts_with($lang, 'it') => 'it',
            str_starts_with($lang, 'pt') => 'pt',
            default => 'en',
        };
    }
}
