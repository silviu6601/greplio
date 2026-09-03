<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;

/**
 * Converts Google post content into a topic-relevant, business-generic visual
 * intent. Vertical-agnostic: only universal human benefit and emotion anchors
 * are recognized. Raw post text, business names, addresses, premises, venue
 * scenes, and offerings are never copied into a prompt.
 */
class GenericVisualIntentService
{
    /**
     * @var array<string, array<int, string>>
     */
    private const FAMILY_LEXICON = [
        'home' => ['home', 'house', 'move', 'moving', 'settle', 'settled', 'settling', 'space', 'living', 'cozy', 'cosy', 'nest'],
        'education' => ['learn', 'learning', 'know', 'knowledge', 'myth', 'myths', 'fact', 'facts', 'explain', 'explained', 'explaining', 'education', 'educational', 'guide', 'guides', 'tips', 'answer', 'answers', 'question', 'questions', 'understand', 'understanding'],
        'planning' => ['plan', 'plans', 'planning', 'future', 'growth', 'grow', 'growing', 'saving', 'savings', 'budget', 'invest', 'investing', 'retire', 'retirement', 'goal', 'goals', 'organize', 'organized', 'prepared', 'readiness', 'decision', 'decisions'],
        'seasonal' => ['holiday', 'holidays', 'christmas', 'summer', 'winter', 'spring', 'autumn', 'fall', 'seasonal', 'gift', 'gifts', 'festive'],
        'active' => ['active', 'sport', 'sports', 'exercise', 'fitness', 'workout', 'run', 'running', 'ride', 'cycling', 'swim', 'swimming', 'play', 'playing', 'game', 'games', 'outdoor', 'adventure', 'travel', 'trip', 'protect', 'protection', 'protected', 'protecting', 'safe', 'safety'],
        'rest' => ['sleep', 'sleeping', 'rest', 'rested', 'resting', 'night', 'bedtime', 'morning', 'recovery', 'recovering', 'unwind', 'unwinding', 'nap'],
        'care' => ['care', 'caring', 'healthy', 'health', 'wellness', 'hydrate', 'hydrated', 'hydration', 'water', 'fresh', 'freshness', 'clean', 'cleaning', 'cleanliness', 'routine', 'aftercare', 'upkeep', 'maintenance', 'grooming', 'self-care'],
        'family' => ['family', 'families', 'child', 'children', 'kid', 'kids', 'parent', 'parents', 'baby', 'babies', 'grandparent', 'grandparents', 'mom', 'dad', 'mother', 'father', 'teen', 'teenager', 'teenagers', 'happy'],
        'connection' => ['friend', 'friends', 'together', 'community', 'neighbor', 'neighbors', 'neighbour', 'neighbours', 'social', 'gathering', 'celebrate', 'celebration', 'celebrating', 'event', 'welcome', 'welcoming', 'warm', 'warmth', 'thank', 'thanks', 'generous', 'kindness'],
        'calm' => ['anxiety', 'anxious', 'fear', 'fears', 'nervous', 'nervousness', 'stress', 'stressed', 'calm', 'calming', 'relax', 'relaxed', 'relaxing', 'reassure', 'reassuring', 'reassured', 'soothe', 'soothing', 'comfort', 'comfortable', 'gentle', 'worried', 'worry', 'dread', 'relief'],
        'confidence' => ['confidence', 'confident', 'smile', 'smiles', 'smiling', 'radiant', 'glow', 'self-esteem', 'appearance', 'proud', 'achievement', 'shine', 'brighten'],
    ];

    /**
     * Deterministic tie-break order; concrete families win so the concept
     * keeps its topic anchor without industry-specific branches.
     *
     * @var array<int, string>
     */
    private const FAMILY_PRIORITY = [
        'home', 'education', 'planning', 'seasonal', 'active', 'rest',
        'care', 'family', 'connection', 'calm', 'confidence',
    ];

    private const DEFAULT_FAMILY = 'generic';

    /**
     * @var array<string, string>
     */
    private const TOPIC_PHRASES = [
        'home' => 'the comfort of a settled everyday home',
        'education' => 'clear everyday understanding and helpful guidance',
        'planning' => 'clear everyday planning and a confident future',
        'seasonal' => 'warm seasonal moments and generosity',
        'active' => 'active everyday energy and protection',
        'rest' => 'rest, recovery, and everyday wellbeing',
        'care' => 'simple everyday care and fresh wellbeing',
        'family' => 'warm family connection and everyday care',
        'connection' => 'welcoming everyday connection and community',
        'calm' => 'calm, reassuring everyday comfort',
        'confidence' => 'natural everyday confidence and a healthy self-image',
        self::DEFAULT_FAMILY => 'everyday wellbeing and approachable quality',
    ];

    /**
     * @var array<string, string>
     */
    private const SUBJECT_PHRASES = [
        'home' => 'a fictional everyday person feeling settled, comfortable, and welcome',
        'education' => 'a clean everyday moment of clarity and fresh understanding',
        'planning' => 'a simple everyday scene suggesting steady, clear progress',
        'seasonal' => 'fictional everyday people enjoying a warm seasonal moment together',
        'active' => 'a fictional everyday adult moving naturally through an active everyday moment',
        'rest' => 'a fictional everyday adult resting comfortably in a soft neutral everyday moment',
        'care' => 'a calm, clean everyday self-care moment',
        'family' => 'fictional everyday family members sharing a warm natural moment',
        'connection' => 'fictional everyday people sharing a warm welcoming moment',
        'calm' => 'a fictional everyday adult at ease in a calm, supportive everyday moment',
        'confidence' => 'a fictional everyday adult radiating natural, warm confidence',
        self::DEFAULT_FAMILY => 'a soft everyday human or object moment that feels welcoming and approachable',
    ];

    /**
     * @var array<string, string>
     */
    private const MOOD_PHRASES = [
        'home' => 'settled, warm, and unhurried',
        'education' => 'clear, calm, and quietly helpful',
        'planning' => 'reassuring, steady, and forward-looking',
        'seasonal' => 'warm, generous, and festive without being busy',
        'active' => 'energetic, protected, and free',
        'rest' => 'restful, soft, and restorative',
        'care' => 'clean, fresh, and calmly cared-for',
        'family' => 'warm, connected, and naturally affectionate',
        'connection' => 'welcoming, warm, and genuinely social',
        'calm' => 'calm, reassuring, and gently supportive',
        'confidence' => 'confident, warm, and quietly radiant',
        self::DEFAULT_FAMILY => 'approachable, premium, and softly positive',
    ];

    /**
     * @var array<string, GenericVisualMode>
     */
    private const MODE_BY_FAMILY = [
        'home' => GenericVisualMode::GenericEditorial,
        'education' => GenericVisualMode::MacroDetail,
        'planning' => GenericVisualMode::Conceptual,
        'seasonal' => GenericVisualMode::GenericEditorial,
        'active' => GenericVisualMode::GenericEditorial,
        'rest' => GenericVisualMode::GenericEditorial,
        'care' => GenericVisualMode::ObjectStillLife,
        'family' => GenericVisualMode::GenericEditorial,
        'connection' => GenericVisualMode::GenericEditorial,
        'calm' => GenericVisualMode::GenericEditorial,
        'confidence' => GenericVisualMode::GenericEditorial,
        self::DEFAULT_FAMILY => GenericVisualMode::Abstract,
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const COMPOSITIONS = [
        GenericVisualMode::GenericEditorial->value => [
            'candid editorial framing with natural depth of field',
            'relaxed close-medium framing with believable body language',
            'wider framing that keeps the scene simple and uncluttered',
        ],
        GenericVisualMode::ObjectStillLife->value => [
            'clean minimal still-life composition with generous negative space',
            'simple centered arrangement on a plain neutral surface',
            'asymmetric still-life arrangement with soft balance',
        ],
        GenericVisualMode::MacroDetail->value => [
            'tight macro crop with shallow depth of field',
            'extreme close-up that fills the frame with fresh natural texture',
        ],
        GenericVisualMode::Conceptual->value => [
            'symbolic still-life composition with one clear focal idea',
            'conceptual framing that pairs a single everyday object with soft light',
        ],
        GenericVisualMode::Abstract->value => [
            'soft abstract composition of light, colour, and shape',
            'flowing abstract forms with gentle asymmetry',
        ],
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const LIGHTING = [
        GenericVisualMode::GenericEditorial->value => [
            'soft believable natural light',
            'bright airy natural light with gentle contrast',
            'warm natural light with soft shadows',
        ],
        GenericVisualMode::ObjectStillLife->value => [
            'soft window light on a plain neutral surface',
            'gentle directional light with clean, calm shadows',
        ],
        GenericVisualMode::MacroDetail->value => [
            'soft directional natural light that reveals fine texture',
            'delicate side light with a shallow, creamy falloff',
        ],
        GenericVisualMode::Conceptual->value => [
            'soft sculptural light with a single warm accent',
            'gentle gradient light that keeps the composition calm',
        ],
        GenericVisualMode::Abstract->value => [
            'diffuse soft light with smooth tonal gradients',
            'warm backlit glow with gentle colour transitions',
        ],
    ];

    /**
     * @var array<int, string>
     */
    private const OBJECT_BANK = [
        'a simple glass of water',
        'a fresh folded towel',
        'a small green plant',
        'a clean open notebook',
        'a warm neutral throw',
        'a simple everyday cup',
        'a plain wooden surface',
    ];

    public function forPost(LocationSeoSuggestion $post): GenericVisualIntent
    {
        return $this->fromContent($this->contentText($post));
    }

    public function prompt(LocationSeoSuggestion $post): string
    {
        return $this->forPost($post)->toPrompt();
    }

    /**
     * @param  array<int, string>  $reasonCodes
     */
    public function saferRetryIntent(LocationSeoSuggestion $post, array $reasonCodes, int $attempt): GenericVisualIntent
    {
        $text = $this->contentText($post);
        $family = $this->familyFrom($text);
        $seed = abs(crc32($text !== '' ? $text : $family));

        return $this->buildIntent($family, $this->saferMode($family, $reasonCodes, $attempt, $seed), $seed + $attempt);
    }

    /**
     * @param  array<int, string>  $reasonCodes
     */
    public function saferRetryPrompt(LocationSeoSuggestion $post, array $reasonCodes, int $attempt): string
    {
        $intent = $this->saferRetryIntent($post, $reasonCodes, $attempt);

        return trim($intent->toPrompt().' '.$this->retryCorrection($reasonCodes, $attempt));
    }

    private function fromContent(string $text): GenericVisualIntent
    {
        $family = $this->familyFrom($text);
        $seed = abs(crc32($text !== '' ? $text : $family));

        return $this->buildIntent($family, $this->modeForFamily($family), $seed);
    }

    private function buildIntent(string $family, GenericVisualMode $mode, int $seed): GenericVisualIntent
    {
        $environment = match ($mode) {
            GenericVisualMode::GenericEditorial => GenericVisualIntent::ENVIRONMENT_GENERIC,
            GenericVisualMode::ObjectStillLife,
            GenericVisualMode::Conceptual => GenericVisualIntent::ENVIRONMENT_NEUTRAL,
            GenericVisualMode::MacroDetail => GenericVisualIntent::ENVIRONMENT_STUDIO,
            GenericVisualMode::Abstract => GenericVisualIntent::ENVIRONMENT_STYLIZED,
        };

        return new GenericVisualIntent(
            topic: self::TOPIC_PHRASES[$family] ?? self::TOPIC_PHRASES[self::DEFAULT_FAMILY],
            visual_mode: $mode,
            primary_subject: $this->subjectFor($family, $mode),
            supporting_objects: $this->objectsFor($mode, $seed),
            composition: $this->pick(self::COMPOSITIONS[$mode->value], $seed),
            lighting: $this->pick(self::LIGHTING[$mode->value], $seed),
            mood: self::MOOD_PHRASES[$family] ?? self::MOOD_PHRASES[self::DEFAULT_FAMILY],
            environment_specificity: $environment,
            allowed_visual_claims: $this->allowedClaims($mode),
            prohibited_visual_claims: $this->prohibitedClaims(),
        );
    }

    /**
     * @param  array<int, string>  $reasonCodes
     */
    private function saferMode(string $family, array $reasonCodes, int $attempt, int $seed): GenericVisualMode
    {
        if ($this->hasRealityRisk($reasonCodes)) {
            $safeModes = $attempt > 1
                ? [GenericVisualMode::Conceptual, GenericVisualMode::Abstract]
                : [GenericVisualMode::ObjectStillLife, GenericVisualMode::MacroDetail];

            return $safeModes[$seed % count($safeModes)];
        }

        if (in_array(ActualPixelRealityClassifier::LOW_TOPIC_RELEVANCE, $reasonCodes, true)) {
            return in_array($this->modeForFamily($family), [
                GenericVisualMode::GenericEditorial,
                GenericVisualMode::ObjectStillLife,
                GenericVisualMode::MacroDetail,
                GenericVisualMode::Conceptual,
            ], true)
                ? $this->modeForFamily($family)
                : GenericVisualMode::GenericEditorial;
        }

        return $this->modeForFamily($family);
    }

    /**
     * @param  array<int, string>  $reasonCodes
     */
    private function retryCorrection(array $reasonCodes, int $attempt): string
    {
        if ($this->hasRealityRisk($reasonCodes)) {
            return "Retry {$attempt}: safer generic direction - use a tight, object-led composition "
                .'(still life, macro, conceptual, or abstract) with no people and no scene that could be '
                .'mistaken for a real business or real location.';
        }

        if (in_array(ActualPixelRealityClassifier::LOW_TOPIC_RELEVANCE, $reasonCodes, true)) {
            return "Retry {$attempt}: keep a clear, visible connection to the topic benefit through an "
                .'everyday object, activity, or mood; do not rely on generic decoration.';
        }

        if (in_array(ActualPixelRealityClassifier::LOW_PROFESSIONAL_QUALITY, $reasonCodes, true)) {
            return "Retry {$attempt}: tighten the crop and raise professional quality with clean "
                .'composition, believable texture, and refined lighting.';
        }

        return "Retry {$attempt}: vary composition, lighting, and framing while keeping the visual "
            .'fictional and business-generic.';
    }

    /**
     * @param  array<int, string>  $reasonCodes
     */
    private function hasRealityRisk(array $reasonCodes): bool
    {
        return array_intersect($reasonCodes, ActualPixelRealityClassifier::genericRealityCodes()) !== [];
    }

    private function familyFrom(string $text): string
    {
        $haystack = mb_strtolower($text);
        $scores = [];

        foreach (self::FAMILY_LEXICON as $family => $words) {
            $pattern = '/\b(?:'.implode('|', array_map(
                fn (string $word): string => preg_quote($word, '/'),
                $words,
            )).')\b/u';
            preg_match_all($pattern, $haystack, $matches);
            $scores[$family] = count($matches[0] ?? []);
        }

        $best = self::DEFAULT_FAMILY;
        $bestScore = 0;
        foreach (self::FAMILY_PRIORITY as $family) {
            if (($scores[$family] ?? 0) > $bestScore) {
                $best = $family;
                $bestScore = $scores[$family];
            }
        }

        return $best;
    }

    private function modeForFamily(string $family): GenericVisualMode
    {
        return self::MODE_BY_FAMILY[$family] ?? GenericVisualMode::Abstract;
    }

    private function subjectFor(string $family, GenericVisualMode $mode): string
    {
        if ($mode !== GenericVisualMode::GenericEditorial) {
            return match ($mode) {
                GenericVisualMode::ObjectStillLife => 'a clean still life of simple everyday objects that quietly evoke the topic benefit',
                GenericVisualMode::MacroDetail => 'a macro detail of a fresh, simple everyday object tied to the topic benefit',
                GenericVisualMode::Conceptual => 'one clear everyday symbol that expresses the topic benefit without a literal scene',
                GenericVisualMode::Abstract => 'no literal subject; the concept is carried by light, colour, and shape',
                default => self::SUBJECT_PHRASES[$family] ?? self::SUBJECT_PHRASES[self::DEFAULT_FAMILY],
            };
        }

        return self::SUBJECT_PHRASES[$family] ?? self::SUBJECT_PHRASES[self::DEFAULT_FAMILY];
    }

    /**
     * @return array<int, string>
     */
    private function objectsFor(GenericVisualMode $mode, int $seed): array
    {
        if (! in_array($mode, [GenericVisualMode::ObjectStillLife, GenericVisualMode::MacroDetail, GenericVisualMode::Conceptual], true)) {
            return [];
        }

        $count = $mode === GenericVisualMode::Conceptual ? 1 : 2;
        $offset = $seed % count(self::OBJECT_BANK);
        $rotated = [...array_slice(self::OBJECT_BANK, $offset), ...array_slice(self::OBJECT_BANK, 0, $offset)];

        return array_slice($rotated, 0, $count);
    }

    /**
     * @return array<int, string>
     */
    private function allowedClaims(GenericVisualMode $mode): array
    {
        $claims = [
            'fictional, unidentifiable everyday people or everyday objects only',
            'the topic benefit is represented through emotion, mood, or a simple everyday detail',
        ];

        $claims[] = match ($mode) {
            GenericVisualMode::GenericEditorial => 'natural believable human expression when people are shown',
            GenericVisualMode::ObjectStillLife,
            GenericVisualMode::MacroDetail => 'clean everyday objects only; no branded or specialised equipment',
            GenericVisualMode::Conceptual => 'a symbolic visual metaphor; no literal business scene',
            GenericVisualMode::Abstract => 'no literal subject; mood, light, and colour carry the concept',
        };

        return $claims;
    }

    /**
     * @return array<int, string>
     */
    private function prohibitedClaims(): array
    {
        return [
            'any implication that the image depicts a real business or a real place',
            'business or personal names, branding, logos, signage, or readable text',
            'street or location details, landmarks, or recognisable geography',
            'real buildings, rooms, venues, or facilities of any business',
            'people shown as working for, or receiving services from, a business',
            'exact real products, services, prices, menus, offers, or results',
            'uniformed service scenes, equipment, instruments, or procedures',
            'before/after comparisons or testimonial-style imagery',
        ];
    }

    private function contentText(LocationSeoSuggestion $post): string
    {
        $parts = [
            (string) $post->title,
            (string) $post->summary,
            (string) $post->suggested_post_text,
        ];

        if (filled($post->post_source_record_id)) {
            $candidate = LocationSeoSuggestion::query()->find((int) $post->post_source_record_id);
            if ($candidate !== null) {
                $parts[] = (string) $candidate->title;
                $parts[] = (string) $candidate->summary;
                $parts[] = (string) $candidate->suggested_post_text;
            }
        }

        return implode(' ', array_filter($parts, fn (string $part): bool => trim($part) !== ''));
    }

    /**
     * @param  array<int, string>  $options
     */
    private function pick(array $options, int $seed): string
    {
        return $options[abs($seed) % count($options)];
    }
}
