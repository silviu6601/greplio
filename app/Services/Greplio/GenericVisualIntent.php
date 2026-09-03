<?php

namespace App\Services\Greplio;

use InvalidArgumentException;

/**
 * Business-generic visual intent for AI-generated Google post imagery.
 *
 * The intent is derived from the post's topic benefit, never from the
 * business name, address, premises, venue scene, staff, or offerings. REAL
 * environment specificity is reserved for verified business media and is
 * never allowed for AI-generated imagery.
 */
class GenericVisualIntent
{
    public const ENVIRONMENT_GENERIC = 'GENERIC';

    public const ENVIRONMENT_NEUTRAL = 'NEUTRAL';

    public const ENVIRONMENT_STUDIO = 'STUDIO';

    public const ENVIRONMENT_STYLIZED = 'STYLIZED';

    public const ENVIRONMENT_REAL = 'REAL';

    public const FIREWALL = 'Business-reality firewall (always applies): the image is a fictional, '
        .'business-generic concept and must never depict or imply any real business or real place. '
        .'Do not include any business or personal name, branding, logo, signage, or readable text; '
        .'no street, location, neighbourhood, landmark, or recognisable geography; no real building, '
        .'room, venue, or facility; no people shown as working for, or receiving services from, the '
        .'business; and no exact real products, services, prices, menus, offers, or results. People '
        .'and objects may appear only as unidentifiable fictional representations of the topic benefit.';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_ENVIRONMENTS = [
        self::ENVIRONMENT_GENERIC,
        self::ENVIRONMENT_NEUTRAL,
        self::ENVIRONMENT_STUDIO,
        self::ENVIRONMENT_STYLIZED,
    ];

    /**
     * @param  array<int, string>  $supporting_objects
     * @param  array<int, string>  $allowed_visual_claims
     * @param  array<int, string>  $prohibited_visual_claims
     */
    public function __construct(
        public string $topic,
        public GenericVisualMode $visual_mode,
        public string $primary_subject,
        public array $supporting_objects,
        public string $composition,
        public string $lighting,
        public string $mood,
        public string $environment_specificity,
        public array $allowed_visual_claims,
        public array $prohibited_visual_claims,
    ) {
        if ($environment_specificity === self::ENVIRONMENT_REAL) {
            throw new InvalidArgumentException('AI-generated imagery must never use REAL environment specificity.');
        }

        if (! in_array($environment_specificity, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new InvalidArgumentException('Unsupported environment specificity: '.$environment_specificity);
        }
    }

    public function toPrompt(): string
    {
        $objects = $this->supporting_objects === []
            ? 'none (human-led concept without branded or specialised objects)'
            : implode(', ', $this->supporting_objects);

        return trim(
            'GENERIC_VISUAL_INTENT '.$this->visual_mode->value
            .' | Fictional business-generic visual concept for a consumer social-media post. '
            .'Topic intent: '.$this->topic.'. '
            .'Visual mode: '.$this->visual_mode->label().'. '
            .'Primary subject: '.$this->primary_subject.'. '
            .'Supporting objects: '.$objects.'. '
            .'Composition: '.$this->composition.'. '
            .'Lighting: '.$this->lighting.'. '
            .'Mood: '.$this->mood.'. '
            .'Environment specificity: '.$this->environment_specificity
            .' ('.$this->environmentPhrase().'). '
            .'Allowed visual claims: '.implode('; ', $this->allowed_visual_claims).'. '
            .'Prohibited visual claims: '.implode('; ', $this->prohibited_visual_claims).'. '
            .'Photography style: premium professional editorial quality with believable natural '
            .'texture, balanced composition, and no visual text or artifact noise. '
            .self::FIREWALL
        );
    }

    private function environmentPhrase(): string
    {
        return match ($this->environment_specificity) {
            self::ENVIRONMENT_GENERIC => 'generic unidentifiable everyday surroundings',
            self::ENVIRONMENT_NEUTRAL => 'neutral minimal space with no identifying details',
            self::ENVIRONMENT_STUDIO => 'clean studio setting with no identifying details',
            self::ENVIRONMENT_STYLIZED => 'stylized non-literal space with no identifying details',
            default => 'generic non-literal surroundings',
        };
    }
}
