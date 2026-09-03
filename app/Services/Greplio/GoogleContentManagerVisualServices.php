<?php

namespace App\Services\Greplio;

use App\Constants\GreplioVisual;
use App\Constants\IndustryBusinessType;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 20C — bounded visual-profile, vertical-policy and image-context
 * helpers used by the existing Google Post / Content Manager pipeline.
 *
 * The business visual profile lives on the existing per-client
 * BrandVoiceSetting row; locations may carry optional subtle overrides.
 * No provider call is made from these services.
 */
class GoogleContentManagerVisualServices
{
    /**
     * Bounded warm-climate tokens (state/country/region). Used only to keep
     * seasonal imagery light-weather appropriate; never sent to prompts.
     */
    private const WARM_CLIMATE_TOKENS = [
        'florida', 'fl', 'miami', 'texas', 'tx', 'arizona', 'az', 'california', 'ca',
        'nevada', 'nv', 'louisiana', 'la', 'georgia', 'ga', 'alabama', 'al',
        'mississippi', 'ms', 'south carolina', 'sc', 'hawaii', 'puerto rico',
        'bahamas', 'jamaica', 'cayman', 'costa rica', 'panama', 'mexico', 'spain',
        'italy', 'greece', 'portugal', 'uae', 'dubai', 'qatar', 'saudi', 'oman',
        'egypt', 'thailand', 'vietnam', 'philippines', 'malaysia', 'singapore',
        'indonesia', 'india', 'sri lanka', 'brazil', 'australia', 'kenya', 'nigeria',
    ];

    /**
     * Bounded southern-hemisphere country names/codes for calendar seasons.
     */
    private const SOUTHERN_HEMISPHERE_TOKENS = [
        'australia', 'au', 'new zealand', 'nz', 'fiji', 'fj', 'papua new guinea', 'pg',
        'indonesia', 'id', 'brazil', 'br', 'argentina', 'ar', 'chile', 'cl', 'uruguay',
        'uy', 'paraguay', 'py', 'bolivia', 'bo', 'peru', 'pe', 'south africa', 'za',
        'namibia', 'na', 'botswana', 'bw', 'zimbabwe', 'zw', 'zambia', 'zm',
        'mozambique', 'mz', 'madagascar', 'mg', 'angola', 'ao',
    ];

    /**
     * Business profile values with safe defaults when none is configured.
     *
     * @return array<string, mixed>
     */
    public function businessProfile(Tenant $tenant): array
    {
        $setting = BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->first();
        $tone = $setting?->visual_style ?: 'Warm and professional';
        $subjects = is_array($setting?->preferred_subjects) ? $setting->preferred_subjects : [];

        return [
            'visual_style' => (string) ($setting?->visual_style ?: 'Warm and professional'),
            'image_tone' => (string) ($setting?->image_tone ?: 'Natural and welcoming'),
            'preferred_composition' => (string) ($setting?->preferred_composition ?: 'Editorial lifestyle'),
            'preferred_subjects' => array_values(array_filter(array_map('strval', $subjects))),
            'people_policy' => (string) ($setting?->people_policy ?: GreplioVisual::PEOPLE_NATURAL_LIFESTYLE),
            'environment_policy' => (string) ($setting?->environment_policy ?: 'neutral'),
            'brand_color_hints' => array_values(array_filter(array_map('strval', $setting?->brand_color_hints ?? []))),
            'avoid_list' => array_values(array_filter(array_map('strval', $setting?->avoid_list ?? []))),
            'custom_visual_instructions' => (string) ($setting?->custom_visual_instructions ?: ''),
            'ai_image_policy' => (string) ($setting?->ai_image_policy ?: GreplioVisual::AI_POLICY_AI_ALLOWED),
            'source_row' => 'BrandVoiceSetting',
            'profile_key' => 'brand_voice_visual_v1',
            'tone_label' => $tone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function locationOverride(Location $location): array
    {
        $useBusinessProfile = $location->visual_use_business_profile;

        return [
            'enabled' => $useBusinessProfile === false,
            'mood' => (string) ($location->visual_mood ?: ''),
            'environment' => (string) ($location->visual_environment ?: ''),
            'notes' => (string) ($location->visual_notes ?: ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function verticalPolicy(string $businessType): array
    {
        $category = strtolower((string) $businessType);
        $group = match (true) {
            str_contains($category, 'dental'), str_contains($category, 'dentist'), str_contains($category, 'clinic'), str_contains($category, 'medical') => 'dental',
            str_contains($category, 'restaurant'), str_contains($category, 'cafe'), str_contains($category, 'bar'), str_contains($category, 'food') => 'restaurant',
            str_contains($category, 'hotel'), str_contains($category, 'resort'), str_contains($category, 'spa'), str_contains($category, 'lodging') => 'hospitality',
            str_contains($category, 'real estate'), str_contains($category, 'property'), str_contains($category, 'realtor') => 'real_estate',
            str_contains($category, 'auto'), str_contains($category, 'car '), str_contains($category, 'mechanic'), str_contains($category, 'garage') => 'automotive',
            default => 'general',
        };

        return match ($group) {
            'dental' => [
                'group' => 'dental',
                'label' => 'Dental and oral health',
                'preferred' => ['generic smiling adults in everyday lifestyle settings', 'natural candid portraits', 'family lifestyle moments', 'clean wellness aesthetic', 'confident natural smiles'],
                'avoid' => [
                    'dental chair',
                    'dental operatory',
                    'treatment room',
                    'reception desk',
                    'clinic exterior',
                    'clinic interior',
                    'dental lamp',
                    'dental drill',
                    'dental instruments',
                    'dental trays',
                    'implant hardware model',
                    'tooth model',
                    'dentures model',
                    'x-ray',
                    'medical monitor',
                    'dentist uniform',
                    'scrubs',
                    'medical gloves',
                    'clinical procedure',
                    'fake dentist or staff',
                    'patient treatment scenes',
                    'graphic procedure close-ups',
                    'before/after imagery',
                    'unrealistic perfect teeth',
                    'medical outcome implication',
                    'generated business signage or logo',
                ],
                'misrepresentation_risks' => ['clinic premises', 'dentist identity', 'patient identity', 'guaranteed outcome', 'before/after result'],
            ],
            'restaurant' => [
                'group' => 'restaurant',
                'label' => 'Food and hospitality',
                'preferred' => ['generic cuisine atmosphere', 'table lifestyle', 'seasonal dining mood'],
                'avoid' => ['a specific invented dish presented as a real menu item', 'exact interior or terrace', 'staff identity', 'business signage or logo'],
                'misrepresentation_risks' => ['actual menu item', 'actual premises'],
            ],
            'hospitality' => [
                'group' => 'hospitality',
                'label' => 'Hotel and hospitality',
                'preferred' => ['destination mood', 'seasonal travel lifestyle', 'calm hospitality atmosphere'],
                'avoid' => ['a generated room, pool, spa, view, lobby or restaurant presented as the property', 'staff identity', 'business signage or logo'],
                'misrepresentation_risks' => ['actual room', 'actual view', 'actual amenities'],
            ],
            'real_estate' => [
                'group' => 'real_estate',
                'label' => 'Real estate',
                'preferred' => ['market education mood', 'homeownership lifestyle', 'seasonal neighborhood life', 'generic interior design themes'],
                'avoid' => ['a specific listed property interior/exterior/view', 'exact neighborhood amenity', 'business signage or logo'],
                'misrepresentation_risks' => ['specific listing', 'property address', 'actual amenity'],
            ],
            'automotive' => [
                'group' => 'automotive',
                'label' => 'Automotive and service',
                'preferred' => ['generic automotive details', 'tools', 'maintenance concepts', 'driving lifestyle imagery'],
                'avoid' => ['customer garage/workshop/service bays', 'technician identity', 'a specific customer vehicle', 'business signage or logo'],
                'misrepresentation_risks' => ['actual premises', 'actual technicians', 'specific customer car'],
            ],
            default => [
                'group' => 'general',
                'label' => 'General business',
                'preferred' => ['professional natural lifestyle imagery', 'clean category-appropriate atmosphere'],
                'avoid' => ['fake premises', 'fake staff', 'business signage or logo', 'readable text'],
                'misrepresentation_risks' => ['specific real premises', 'specific real people'],
            ],
        };
    }

    /**
     * Structured context for one post: bounded visual inputs only. Never
     * includes addresses, phone numbers, private notes, staff names, customer
     * data or reviews.
     *
     * @return array<string, mixed>
     */
    public function contextFor(LocationSeoSuggestion $post, Tenant $tenant): array
    {
        /** @var Location|null $location */
        $location = $post->location;
        $profile = $this->businessProfile($tenant);
        $override = $location !== null ? $this->locationOverride($location) : [];
        $snapshot = $location !== null
            ? BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first()
            : null;
        $businessType = (string) ($snapshot?->primary_category
            ?: ($snapshot?->additional_categories[0] ?? ''));
        $policy = $this->verticalPolicy($businessType);

        $text = $this->sanitizeTopic((string) ($post->suggested_post_text ?: $post->title ?: ''));
        $people = $profile['people_policy'] === GreplioVisual::PEOPLE_AVOID ? 'no people; abstract or environmental imagery only' : 'generic lifestyle subjects allowed; never imply they are customers, patients, staff or the owner';
        $locationVisual = $this->abstractLocationMood($location, $override, $text, $policy['group']);
        $seasonPlan = $this->seasonPlanFor($post, $location, $override, $text);
        $rotation = $this->rotationIndexFor($post);
        $firewall = $this->firewallSpecFor($policy['group'], $this->industryKeyForTenant($tenant));
        $concept = $this->visualConceptFor($policy['group'], $text, $seasonPlan, $profile, $locationVisual['mood'], $rotation, $firewall);

        $forbidden = array_values(array_unique(array_merge([
            'actual business premises or interior',
            'actual staff or customers',
            'business signage',
            'logo or brand mark',
            'readable text, numbers, prices or CTA buttons',
            'before/after or guaranteed-result imagery',
            'clinical procedure or treatment scene',
        ], $policy['avoid'], array_map('strval', $profile['avoid_list']))));

        $structured = [
            'visual_archetype' => $concept['archetype'],
            'depiction_mode' => (string) ($concept['depiction_mode'] ?? $firewall['depiction_mode'] ?? 'CONCEPTUAL'),
            'environment_specificity' => (string) ($concept['environment_specificity'] ?? $firewall['environment_specificity'] ?? 'NONE'),
            'business_reality_risk' => (string) ($concept['business_reality_risk'] ?? $firewall['risk'] ?? 'MODERATE'),
            'allowed_objects' => (string) ($concept['allowed_objects'] ?? implode(' | ', (array) ($firewall['allowed_objects'] ?? []))),
            'allowed_people_context' => (string) ($concept['allowed_people_context'] ?? $firewall['allowed_people_context'] ?? 'none'),
            'prohibited_business_details' => array_values(array_unique(array_merge(
                $forbidden,
                array_map('strval', (array) ($firewall['forbidden_extra'] ?? [])),
            ))),
            'subject' => $concept['subject'],
            'scene' => $concept['scene'],
            'primary_human_subject' => $concept['human_subject'],
            'emotional_direction' => $concept['emotion'],
            'safe_visual_metaphor' => $concept['metaphor'],
            'visual_style' => $profile['visual_style'],
            'composition' => $profile['preferred_composition'],
            'business_mood' => $profile['image_tone'],
            'location_visual_strength' => $locationVisual['strength'],
            'location_mood' => $locationVisual['mood'],
            'season' => $seasonPlan['label'],
            'visual_variant' => (string) ($concept['variant'] ?? 'topic-default'),
            'people_policy' => $people,
            'people' => $profile['people_policy'],
            'specificity_level' => GreplioVisual::SPECIFICITY_LEVEL_BUSINESS_LOCATION_MOOD,
            'specificity_ceiling' => 'industry/business/location mood only; never actual premises, staff, products or results',
            'forbidden_elements' => $forbidden,
            'safety_notes' => 'benefit-first, human-first editorial lifestyle artwork; no documentary photo of a real business and no clinical/equipment catalog imagery',
            'topic' => Str::limit($text, 300),
            'fingerprint' => $this->fingerprint($post, $tenant, $profile, $override, $policy, $businessType),
        ];

        return $structured;
    }

    /**
     * Deterministic fingerprint over bounded relevant inputs only (no
     * irrelevant database timestamps).
     *
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $override
     * @param  array<string, mixed>  $policy
     */
    public function fingerprint(LocationSeoSuggestion $post, Tenant $tenant, array $profile, array $override, array $policy, string $businessType): string
    {
        $text = Str::lower(trim(preg_replace('/\s+/u', ' ', (string) ($post->suggested_post_text ?: $post->title ?: '')) ?? ''));
        $locationVisual = $this->abstractLocationMood($post->location, $override, $text, $policy['group']);
        $seasonPlan = $this->seasonPlanFor($post, $post->location, $override, $text);
        $rotation = $this->rotationIndexFor($post);
        $concept = $this->visualConceptFor(
            $policy['group'],
            $text,
            $seasonPlan,
            $profile,
            $locationVisual['mood'],
            $rotation,
        );

        return sha1(json_encode([
            'text' => sha1($text),
            'profile_key' => $profile['profile_key'],
            'visual_style' => $profile['visual_style'],
            'people_policy' => $profile['people_policy'],
            'ai_policy' => $profile['ai_image_policy'],
            'location_mood' => $override['enabled'] ? ($override['mood'].'|'.$override['environment']) : '',
            'vertical_group' => $policy['group'],
            'business_type' => Str::lower($businessType),
            'visual_archetype' => $concept['archetype'],
            'visual_variant' => (string) ($concept['variant'] ?? 'topic-default'),
            'season' => $seasonPlan['label'],
            'location_visual_strength' => $locationVisual['strength'],
            'model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Deterministic positive-first visual direction used by the existing
     * image generator. The concept (archetype + human subject) comes first;
     * the topic relation and prohibitions come after, and literal locations
     * are never sent into prompts for ordinary service/education posts.
     */
    public function visualDirection(LocationSeoSuggestion $post, Tenant $tenant): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $post->tenant_id)
            ->where('location_id', $post->location_id)
            ->latest('synced_at')
            ->first();
        $businessType = (string) ($snapshot?->primary_category
            ?: ($snapshot?->additional_categories[0] ?? ''));
        $policy = $this->verticalPolicy($businessType);
        $text = mb_strtolower((string) $post->suggested_post_text);
        /** @var Location|null $location */
        $location = $post->location;
        $profile = $this->businessProfile($tenant);
        $override = $location !== null ? $this->locationOverride($location) : [];
        $locationVisual = $this->abstractLocationMood($location, $override, $text, $policy['group']);
        $seasonPlan = $this->seasonPlanFor($post, $location, $override, $text);
        $rotation = $this->rotationIndexFor($post);
        $firewall = $this->firewallSpecFor($policy['group'], $this->industryKeyForTenant($tenant));

        if ($policy['group'] === 'dental') {
            $concept = $this->visualConceptFor('dental', $text, $seasonPlan, $profile, $locationVisual['mood'], $rotation, $firewall);

            return $this->positiveDirection($concept, $profile, $locationVisual['mood'], true);
        }

        if (str_contains($text, 'rooftop') || str_contains($text, 'skyline') || str_contains($text, 'city lights')) {
            $direction = 'Show an upscale rooftop-evening editorial lifestyle scene evoking warm city lights at dusk and relaxed social hospitality; never a documentary photo of a specific venue.';
        } elseif (
            str_contains($text, 'feedback')
            || str_contains($text, 'review')
            || str_contains($text, 'păreri')
            || str_contains($text, 'experiență')
            || str_contains($text, 'opinie')
        ) {
            $direction = 'Show a warm hospitality lifestyle scene: a softly lit table with elegant tableware and a small blank note card, evoking genuine customer feedback and a welcoming atmosphere; no readable text.';
        } else {
            $concept = $this->visualConceptFor($policy['group'], $text, $seasonPlan, $profile, $locationVisual['mood'], $rotation, $firewall);

            return $this->positiveDirection($concept, $profile, $locationVisual['mood'], false);
        }

        if (filled($profile['visual_style']) && $profile['visual_style'] !== 'Warm and professional') {
            $direction .= ' '.strtolower((string) $profile['visual_style']).' feel.';
        }
        if ($profile['people_policy'] === GreplioVisual::PEOPLE_AVOID) {
            $direction .= ' Avoid people entirely; use abstract or environmental imagery instead.';
        }
        if (filled($locationVisual['mood'])) {
            $direction .= ' '.ucfirst($locationVisual['mood']).'.';
        }
        $direction .= ' No actual premises, no staff identity, no business signage, no logo, no readable text, no before/after comparison.';

        return $direction;
    }

    /**
     * Deterministic benefit-first concept. The topic branch fixes what the
     * image is ABOUT (archetype, subject, emotion); the deterministic
     * rotation then varies only safe composition/scene options so consecutive
     * posts never repeat the same look. Rotation is aesthetic variety only:
     * no protected traits, no random selection, and topic relevance is never
     * sacrificed.
     *
     * @param  array{label: string, decor: string}  $seasonPlan
     * @param  array<string, mixed>  $profile
     * @return array<string, string>
     */
    private function visualConceptFor(string $policyGroup, string $text, array $seasonPlan, array $profile, string $abstractMood, int $rotation = 0, array $firewall = []): array
    {
        $peopleAvoid = ($profile['people_policy'] ?? '') === GreplioVisual::PEOPLE_AVOID;
        $lower = mb_strtolower($text);
        $family = str_contains($lower, 'child') || str_contains($lower, 'children') || str_contains($lower, 'kid') || str_contains($lower, 'kids') || str_contains($lower, 'family') || str_contains($lower, 'families') || str_contains($lower, 'parent');
        $seasonal = $seasonPlan['label'] !== 'season-neutral';
        $mood = filled($abstractMood) ? $abstractMood : 'soft natural daylight, contemporary everyday lifestyle mood';

        if ($peopleAvoid) {
            $scene = 'soft natural light, airy neutral surfaces and subtle organic or seasonal accents';
            if ($seasonal) {
                $scene .= ', with '.$seasonPlan['decor'];
            }

            return [
                'archetype' => $seasonal ? GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE : GreplioVisual::ARCHETYPE_GENERAL_WELLNESS,
                'subject' => 'a clean, calm abstract wellness concept',
                'scene' => $scene,
                'human_subject' => 'none',
                'emotion' => 'calm, fresh, reassuring wellbeing',
                'metaphor' => $seasonal ? 'warm seasonal wellness without people or clinical objects' : 'freshness and confidence without people or clinical objects',
                'variant' => 'no-people-abstract',
            ];
        }

        if ($policyGroup !== 'dental') {
            $concept = match ($policyGroup) {
                'restaurant' => [
                    'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                    'subject' => 'people enjoying food and conversation together',
                    'scene' => 'a warm neutral dining or outdoor lifestyle setting',
                    'human_subject' => 'happy diners in a generic setting',
                    'emotion' => 'social, welcoming, enjoyable',
                    'metaphor' => 'the enjoyment of good food and company — never the actual restaurant or an invented dish',
                ],
                'hospitality' => [
                    'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                    'subject' => 'a relaxed traveller or group enjoying a calm lifestyle moment',
                    'scene' => 'a bright neutral travel or leisure setting',
                    'human_subject' => 'relaxed people at ease',
                    'emotion' => 'relaxed, restorative, welcoming',
                    'metaphor' => 'travel ease and calm — never a generated hotel room, pool or view presented as the property',
                ],
                'real_estate' => [
                    'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                    'subject' => 'people enjoying everyday life at home or in a neighbourhood',
                    'scene' => 'a bright neutral home or community lifestyle setting',
                    'human_subject' => 'people comfortable in everyday life',
                    'emotion' => 'settled, confident, at home',
                    'metaphor' => 'homeownership and community life — never a specific listed property',
                ],
                'automotive' => [
                    'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                    'subject' => 'a driver or active person in an everyday mobility lifestyle moment',
                    'scene' => 'a bright neutral street, road-trip or daily-life setting',
                    'human_subject' => 'driver or traveller relaxed and confident',
                    'emotion' => 'active, confident, carefree',
                    'metaphor' => 'the freedom of everyday mobility — never the customer garage, workshop or a specific vehicle',
                ],
                default => [
                    'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                    'subject' => 'people enjoying an everyday lifestyle moment',
                    'scene' => 'a bright neutral everyday setting',
                    'human_subject' => 'natural smiling people',
                    'emotion' => 'confident, warm and at ease',
                    'metaphor' => 'everyday confidence and wellbeing',
                ],
            };

            $concept = $this->applyRotationVariant($concept, $policyGroup, $rotation);

            if ($seasonal) {
                $concept['archetype'] = GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE;
                $concept['scene'] .= ', with '.$seasonPlan['decor'];
                $concept['metaphor'] = 'warm seasonal lifestyle and everyday wellbeing';
            }

            if ($firewall !== []) {
                $concept = $this->applyRealityFirewall($concept, $policyGroup, $firewall);
            }

            return $concept + ['location_mood' => $mood];
        }

        $concept = match (true) {
            $family => [
                'archetype' => GreplioVisual::ARCHETYPE_FAMILY_LIFESTYLE,
                'subject' => 'a happy family lifestyle moment',
                'scene' => 'a bright neutral home, park or everyday community setting',
                'human_subject' => 'adults and children smiling naturally together',
                'emotion' => 'warm, caring, comfortable and light-hearted',
                'metaphor' => 'family care and healthy confident smiles',
            ],
            str_contains($lower, 'implant') || str_contains($lower, 'missing tooth') || str_contains($lower, 'replacement tooth') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'a confident mature adult (approximately 45–70 years old) in an everyday lifestyle moment',
                'scene' => 'a bright neutral home, cafe-like or outdoor lifestyle setting',
                'human_subject' => 'mature adult smiling naturally with realistic healthy teeth',
                'emotion' => 'confident, comfortable, fully present in everyday life',
                'metaphor' => 'a complete confident smile supporting everyday life — not the implant or any hardware',
            ],
            str_contains($lower, 'whiten') || str_contains($lower, 'bright') || str_contains($lower, 'smile refresh') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT,
                'subject' => 'a warm natural portrait of a smiling adult',
                'scene' => 'a bright airy studio or soft lifestyle background',
                'human_subject' => 'adult with a natural authentic smile and realistic tooth color',
                'emotion' => 'bright, confident, approachable',
                'metaphor' => 'a natural bright smile and self-confidence — not a treatment or extreme whitening',
            ],
            str_contains($lower, 'clean') || str_contains($lower, 'cleaning') || str_contains($lower, 'hygiene') || str_contains($lower, 'polish') || str_contains($lower, 'checkup') || str_contains($lower, 'check-up') || str_contains($lower, 'exam') || str_contains($lower, 'prevent') || str_contains($lower, 'scale') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'a generic smiling adult in an everyday lifestyle setting',
                'scene' => 'a bright neutral home, outdoor or cafe-like lifestyle setting',
                'human_subject' => 'relaxed adult with a natural healthy smile',
                'emotion' => 'fresh, relaxed, confident and comfortable',
                'metaphor' => 'freshness and confidence — never cleaning instruments or a dental office',
            ],
            str_contains($lower, 'anxiety') || str_contains($lower, 'anxious') || str_contains($lower, 'fear') || str_contains($lower, 'nervous') || str_contains($lower, 'scared') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'a calm, reassuring human moment',
                'scene' => 'a soft, warm everyday setting',
                'human_subject' => 'adult looking relaxed and at ease',
                'emotion' => 'calm, supported, at ease',
                'metaphor' => 'comfort and calm — never a treatment scene or clinical object',
            ],
            str_contains($lower, 'root canal') || str_contains($lower, 'endodontic') => [
                'archetype' => GreplioVisual::ARCHETYPE_GENERAL_WELLNESS,
                'subject' => 'a calm, comfortable wellness scene',
                'scene' => 'soft natural light, restful everyday environment',
                'human_subject' => 'relaxed person in a comfortable everyday moment',
                'emotion' => 'relieved, calm, comfortable',
                'metaphor' => 'comfort and relief without any clinical or outcome claim',
            ],
            str_contains($lower, 'bad breath') || str_contains($lower, 'halitosis') || str_contains($lower, 'fresh breath') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'an adult enjoying a fresh everyday moment',
                'scene' => 'bright neutral lifestyle setting with a glass of water or fresh natural accents',
                'human_subject' => 'adult with a natural smile',
                'emotion' => 'fresh, confident, comfortable in conversation',
                'metaphor' => 'everyday freshness and confidence',
            ],
            str_contains($lower, 'brace') || str_contains($lower, 'orthodont') || str_contains($lower, 'aligner') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT,
                'subject' => 'a natural portrait of a smiling young adult or teen',
                'scene' => 'bright lifestyle or studio setting',
                'human_subject' => 'young person smiling naturally',
                'emotion' => 'confident, optimistic, comfortable',
                'metaphor' => 'confidence through the smile journey — never braces hardware or treatment',
            ],
            str_contains($lower, 'mouthguard') || str_contains($lower, 'sport') || str_contains($lower, 'athlete') => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'an active adult in a sport or training lifestyle moment',
                'scene' => 'bright outdoor or gym-like everyday setting',
                'human_subject' => 'active adult smiling naturally',
                'emotion' => 'energetic, protected, confident',
                'metaphor' => 'active lifestyle confidence — never a mouthguard product shot or clinic',
            ],
            default => [
                'archetype' => GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE,
                'subject' => 'a generic smiling adult in an everyday lifestyle setting',
                'scene' => 'a bright neutral home, outdoor or cafe-like lifestyle setting',
                'human_subject' => 'relaxed adult with a natural healthy smile',
                'emotion' => 'confident, comfortable and at ease',
                'metaphor' => 'a healthy confident smile supporting everyday life',
            ],
        };

        $branch = match (true) {
            $family => 'family',
            str_contains($lower, 'implant') || str_contains($lower, 'missing tooth') || str_contains($lower, 'replacement tooth') => 'implants',
            str_contains($lower, 'whiten') || str_contains($lower, 'bright') || str_contains($lower, 'smile refresh') => 'whitening',
            str_contains($lower, 'clean') || str_contains($lower, 'cleaning') || str_contains($lower, 'hygiene') || str_contains($lower, 'polish') || str_contains($lower, 'checkup') || str_contains($lower, 'check-up') || str_contains($lower, 'exam') || str_contains($lower, 'prevent') || str_contains($lower, 'scale') => 'cleaning',
            str_contains($lower, 'anxiety') || str_contains($lower, 'anxious') || str_contains($lower, 'fear') || str_contains($lower, 'nervous') || str_contains($lower, 'scared') => 'anxiety',
            str_contains($lower, 'root canal') || str_contains($lower, 'endodontic') => 'root_canal',
            str_contains($lower, 'bad breath') || str_contains($lower, 'halitosis') || str_contains($lower, 'fresh breath') => 'fresh_breath',
            str_contains($lower, 'brace') || str_contains($lower, 'orthodont') || str_contains($lower, 'aligner') => 'ortho',
            str_contains($lower, 'mouthguard') || str_contains($lower, 'sport') || str_contains($lower, 'athlete') => 'sport',
            default => 'dental_default',
        };

        $concept = $this->applyRotationVariant($concept, $branch, $rotation);

        if ($seasonal) {
            $concept['archetype'] = GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE;
            $concept['scene'] .= ', with '.$seasonPlan['decor'].' (never a decorated office)';
            $concept['metaphor'] = 'warm seasonal lifestyle and everyday confidence — never an operatory or office decoration';
        }

        if ($firewall !== []) {
            $concept = $this->applyRealityFirewall($concept, $policyGroup, $firewall);
        }

        return $concept + ['location_mood' => $mood];
    }

    /**
     * Deterministic rotation memory for the current post. Counts the
     * location's own prior Google post suggestion rows (stable history), so
     * consecutive posts cycle through the safe composition options below.
     * Tenant/location scoped; never random.
     */
    private function rotationIndexFor(LocationSeoSuggestion $post): int
    {
        if ($post->id === null || $post->location_id === null || $post->tenant_id === null) {
            return 0;
        }

        return (int) LocationSeoSuggestion::query()
            ->where('tenant_id', $post->tenant_id)
            ->where('location_id', $post->location_id)
            ->where('id', '<', $post->id)
            ->whereIn('suggestion_type', LocationSeoSuggestion::POST_TYPES)
            ->count();
    }

    /**
     * Apply the rotation option for the concept branch. Index 0 always keeps
     * the branch's original default scene so the first post is unchanged;
     * later entries vary framing, social context and indoor/outdoor setting
     * only. No protected traits are ever used as a targeting criterion.
     *
     * @param  array<string, string>  $concept
     * @return array<string, string>
     */
    private function applyRotationVariant(array $concept, string $branch, int $rotation): array
    {
        $options = $this->variantPools()[$branch] ?? [];
        if ($options === []) {
            $concept['variant'] = $branch.'-topic-default';

            return $concept;
        }

        $entry = $options[$rotation % count($options)];
        foreach (['scene', 'archetype', 'subject', 'human_subject'] as $key) {
            if (array_key_exists($key, $entry)) {
                $concept[$key] = $entry[$key];
            }
        }
        $concept['variant'] = $branch.'-'.(string) ($entry['label'] ?? 'variant');

        return $concept;
    }

    /**
     * Safe composition/scene options per concept branch. Entry index 0 for
     * each branch preserves the original default scene; later entries vary
     * portrait vs candid framing, solo vs social context, and indoor vs
     * outdoor neutral lifestyle settings. Topic-required subjects (family for
     * family topics, mature adult for implants, natural smile portrait for
     * whitening) are never replaced by rotation.
     *
     * @return array<string, array<int, array<string, string>>>
     */
    private function variantPools(): array
    {
        return [
            'cleaning' => [
                ['label' => 'candid-neutral', 'scene' => 'a bright neutral home, outdoor or cafe-like lifestyle setting'],
                ['label' => 'portrait-soft-light', 'archetype' => GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT, 'human_subject' => 'relaxed adult with a natural healthy smile', 'scene' => 'a bright airy portrait-friendly setting with soft daylight and a clean neutral background'],
                ['label' => 'social-duo-cafe', 'subject' => 'two generic adults enjoying an easy, friendly everyday moment', 'human_subject' => 'two relaxed adults with natural healthy smiles', 'scene' => 'a bright neutral cafe-like lifestyle setting where two adults share a relaxed conversation'],
                ['label' => 'outdoor-daylight', 'scene' => 'a bright outdoor everyday lifestyle setting with soft warm natural daylight'],
                ['label' => 'indoor-window-light', 'scene' => 'a bright airy home lifestyle setting with natural window light'],
            ],
            'dental_default' => [
                ['label' => 'candid-neutral', 'scene' => 'a bright neutral home, outdoor or cafe-like lifestyle setting'],
                ['label' => 'portrait-soft-light', 'archetype' => GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT, 'human_subject' => 'relaxed adult with a natural healthy smile', 'scene' => 'a bright airy portrait-friendly setting with soft daylight and a clean neutral background'],
                ['label' => 'social-duo-cafe', 'subject' => 'two generic adults enjoying an easy, friendly everyday moment', 'human_subject' => 'two relaxed adults with natural healthy smiles', 'scene' => 'a bright neutral cafe-like lifestyle setting where two adults share a relaxed conversation'],
                ['label' => 'outdoor-daylight', 'scene' => 'a bright outdoor everyday lifestyle setting with soft warm natural daylight'],
                ['label' => 'indoor-window-light', 'scene' => 'a bright airy home lifestyle setting with natural window light'],
            ],
            'whitening' => [
                ['label' => 'portrait-studio-soft', 'scene' => 'a bright airy studio or soft lifestyle background'],
                ['label' => 'portrait-outdoor-daylight', 'scene' => 'a natural portrait outdoors in soft warm daylight with a clean neutral backdrop'],
                ['label' => 'portrait-window-light', 'scene' => 'a bright airy portrait near a large window with soft natural light'],
                ['label' => 'portrait-cafe-lifestyle', 'scene' => 'a relaxed cafe-like lifestyle portrait with soft daylight'],
            ],
            'implants' => [
                ['label' => 'mature-home-cafe-outdoor', 'scene' => 'a bright neutral home, cafe-like or outdoor lifestyle setting'],
                ['label' => 'mature-home-window', 'scene' => 'a warm bright home lifestyle setting with natural window light'],
                ['label' => 'mature-social-coffee', 'human_subject' => 'mature adult and a friend, both relaxed and smiling naturally', 'scene' => 'a relaxed cafe-like setting sharing a coffee conversation with a friend'],
                ['label' => 'mature-outdoor-daylight', 'scene' => 'a bright outdoor promenade or park lifestyle setting with warm daylight'],
            ],
            'family' => [
                ['label' => 'family-neutral', 'scene' => 'a bright neutral home, park or everyday community setting'],
                ['label' => 'family-home-light', 'scene' => 'a bright home kitchen or living room with natural daylight'],
                ['label' => 'family-park', 'scene' => 'a sunny park or playground lifestyle setting'],
                ['label' => 'family-weekend-outing', 'scene' => 'a relaxed weekend cafe or outdoor outing setting'],
            ],
            'anxiety' => [
                ['label' => 'calm-soft-warm', 'scene' => 'a soft, warm everyday setting'],
                ['label' => 'calm-home-corner', 'scene' => 'a quiet cozy corner at home with soft natural light'],
                ['label' => 'calm-park-bench', 'scene' => 'a calm park bench in gentle daylight'],
            ],
            'root_canal' => [
                ['label' => 'wellness-soft-light', 'scene' => 'soft natural light, restful everyday environment'],
                ['label' => 'wellness-restful-home', 'scene' => 'a bright restful living space with soft natural light'],
                ['label' => 'wellness-outdoor-morning', 'scene' => 'a peaceful outdoor morning scene with gentle daylight'],
            ],
            'fresh_breath' => [
                ['label' => 'fresh-water-accents', 'scene' => 'bright neutral lifestyle setting with a glass of water or fresh natural accents'],
                ['label' => 'fresh-kitchen-cafe', 'scene' => 'a bright neutral kitchen or cafe setting with a glass of fresh water and natural light'],
                ['label' => 'fresh-outdoor-daytime', 'scene' => 'an outdoor daytime lifestyle setting with a fresh natural feel'],
            ],
            'ortho' => [
                ['label' => 'ortho-neutral-studio', 'scene' => 'bright lifestyle or studio setting'],
                ['label' => 'ortho-soft-portrait', 'scene' => 'a bright neutral portrait setting with soft natural light'],
                ['label' => 'ortho-outdoor-portrait', 'scene' => 'an outdoor daytime lifestyle portrait setting'],
            ],
            'sport' => [
                ['label' => 'sport-outdoor-gym', 'scene' => 'bright outdoor or gym-like everyday setting'],
                ['label' => 'sport-outdoor-training', 'scene' => 'an outdoor running or training setting in warm daylight'],
                ['label' => 'sport-indoor-training', 'scene' => 'a bright modern indoor training space with natural accents'],
            ],
            'restaurant' => [
                ['label' => 'dining-neutral', 'scene' => 'a warm neutral dining or outdoor lifestyle setting'],
                ['label' => 'dining-indoor-light', 'scene' => 'a warm neutral indoor dining or cafe-like lifestyle setting with soft natural light'],
                ['label' => 'dining-terrace-daylight', 'scene' => 'an outdoor terrace or sidewalk cafe lifestyle setting in warm natural light'],
            ],
            'hospitality' => [
                ['label' => 'travel-neutral', 'scene' => 'a bright neutral travel or leisure setting'],
                ['label' => 'travel-outdoor-daylight', 'scene' => 'a bright airy outdoor leisure setting with natural daylight'],
                ['label' => 'travel-promenade', 'scene' => 'a relaxed daytime park or promenade setting with natural daylight'],
            ],
            'real_estate' => [
                ['label' => 'home-neutral', 'scene' => 'a bright neutral home or community lifestyle setting'],
                ['label' => 'neighbourhood-life', 'scene' => 'a bright neutral neighbourhood street or community lifestyle setting'],
                ['label' => 'home-airy-everyday', 'scene' => 'a bright airy everyday home setting with natural light (never a specific listed property)'],
            ],
            'automotive' => [
                ['label' => 'mobility-neutral', 'scene' => 'a bright neutral street, road-trip or daily-life setting'],
                ['label' => 'mobility-road-trip', 'scene' => 'an open daytime road-trip setting with natural light'],
                ['label' => 'mobility-city-street', 'scene' => 'a bright neutral city street lifestyle setting with daytime energy'],
            ],
            'general' => [
                ['label' => 'everyday-neutral', 'scene' => 'a bright neutral everyday setting'],
                ['label' => 'everyday-outdoor', 'scene' => 'a bright neutral outdoor everyday setting'],
                ['label' => 'everyday-indoor', 'scene' => 'a bright neutral indoor everyday setting'],
            ],
        ];
    }

    /**
     * Business Reality Firewall — every IndustryBusinessType resolves to a
     * bounded, conservative visual policy. No value may silently fall through
     * to an unrestricted prompt.
     *
     * @return array<string, mixed>
     */
    public function industryFirewallSpec(string $industry): array
    {
        $physicalVenue = [
            IndustryBusinessType::HEALTHCARE, IndustryBusinessType::DENTAL, IndustryBusinessType::MED_SPA,
            IndustryBusinessType::SPA_SALON, IndustryBusinessType::BEAUTY_SALON, IndustryBusinessType::BARBERSHOP,
            IndustryBusinessType::NAIL_SALON, IndustryBusinessType::GYM, IndustryBusinessType::FITNESS_STUDIO,
            IndustryBusinessType::YOGA_STUDIO, IndustryBusinessType::MARTIAL_ARTS, IndustryBusinessType::WELLNESS_CENTER,
            IndustryBusinessType::HOTEL, IndustryBusinessType::RESTAURANT, IndustryBusinessType::CAFE,
            IndustryBusinessType::BAR_PUB, IndustryBusinessType::RETAIL, IndustryBusinessType::AUTO_REPAIR,
            IndustryBusinessType::CAR_DEALERSHIP, IndustryBusinessType::VETERINARY, IndustryBusinessType::PET_SERVICES,
            IndustryBusinessType::DAYCARE, IndustryBusinessType::EDUCATION_TRAINING, IndustryBusinessType::FRANCHISE,
            IndustryBusinessType::REAL_ESTATE,
        ];
        $tradeServices = [
            IndustryBusinessType::HOME_SERVICES, IndustryBusinessType::PLUMBER, IndustryBusinessType::ELECTRICIAN,
            IndustryBusinessType::HVAC, IndustryBusinessType::ROOFING, IndustryBusinessType::CLEANING_SERVICES,
            IndustryBusinessType::MOVING_COMPANY, IndustryBusinessType::PEST_CONTROL,
        ];
        $professional = [
            IndustryBusinessType::LAW_FIRM, IndustryBusinessType::ACCOUNTING_FIRM, IndustryBusinessType::INSURANCE_AGENCY,
            IndustryBusinessType::FINANCIAL_ADVISOR, IndustryBusinessType::PROFESSIONAL_SERVICES,
            IndustryBusinessType::B2B_SERVICES, IndustryBusinessType::B2C_SERVICES, IndustryBusinessType::LOCAL_SERVICES,
            IndustryBusinessType::AGENCY, IndustryBusinessType::LOCAL_SEO_AGENCY, IndustryBusinessType::REPUTATION_AGENCY,
        ];

        $risk = in_array($industry, $physicalVenue, true)
            ? 'HIGH'
            : (in_array($industry, $tradeServices, true) || in_array($industry, $professional, true)
                ? 'MODERATE'
                : 'MODERATE');
        $physical = in_array($industry, $physicalVenue, true) || in_array($industry, $tradeServices, true);
        $exact = in_array($industry, [
            IndustryBusinessType::RESTAURANT, IndustryBusinessType::CAFE, IndustryBusinessType::BAR_PUB,
            IndustryBusinessType::RETAIL, IndustryBusinessType::ECOMMERCE, IndustryBusinessType::CAR_DEALERSHIP,
            IndustryBusinessType::REAL_ESTATE, IndustryBusinessType::PROPERTY_MANAGEMENT,
        ], true);

        $detail = match ($industry) {
            IndustryBusinessType::HOTEL => 'relaxed travel detail — neutral luggage or an open unlabelled travel guide with soft abstract light, no property',
            IndustryBusinessType::RESTAURANT, IndustryBusinessType::CAFE => 'tightly framed generic non-branded culinary detail — fresh ingredients or an unlabelled dish close-up on a neutral abstract background',
            IndustryBusinessType::BAR_PUB => 'tightly framed generic non-branded drinks with soft abstract evening bokeh and no venue environment',
            IndustryBusinessType::DENTAL, IndustryBusinessType::HEALTHCARE => 'a tight natural smile or clean neutral oral-care detail with no clinic environment',
            IndustryBusinessType::GYM, IndustryBusinessType::FITNESS_STUDIO, IndustryBusinessType::YOGA_STUDIO,
            IndustryBusinessType::MARTIAL_ARTS, IndustryBusinessType::WELLNESS_CENTER => 'close-up generic movement or equipment detail on a neutral abstract background',
            IndustryBusinessType::AUTO_REPAIR => 'close-up generic maintenance detail — hands with a neutral tool, no garage environment',
            IndustryBusinessType::REAL_ESTATE => 'generic homeownership concept — keys or an abstract home shape, never a specific property',
            IndustryBusinessType::PROPERTY_MANAGEMENT => 'generic property-care concept — keys, documents or abstract building care, never a specific managed property',
            IndustryBusinessType::ECOMMERCE => 'generic packaging-neutral lifestyle concept for the campaign; never the actual product appearance, packaging or features',
            IndustryBusinessType::DAYCARE => 'abstract child-development concept — books, toys and craft shapes, neutral, no facility or child-as-customer scene',
            IndustryBusinessType::VETERINARY, IndustryBusinessType::PET_SERVICES => 'generic healthy-pet lifestyle detail in a neutral setting',
            IndustryBusinessType::EDUCATION_TRAINING => 'books and learning-tools concept on a neutral abstract background',
            default => in_array($industry, $tradeServices, true)
                ? 'close-up generic service/tool detail on a neutral background, no customer home or branded vehicle'
                : (in_array($industry, $professional, true)
                    ? 'abstract professional trust/planning concept — neutral desk objects, no office, no people-as-staff'
                    : 'generic conceptual visual relevant to the post, no premises, no people-as-business-reality'),
        };

        $forbiddenExtra = match ($industry) {
            IndustryBusinessType::BAR_PUB => ['rooftop terrace or layout', 'terrace furniture', 'skyline presented as the venue view', 'bar counter', 'staff', 'signage', 'drinks presented as exact menu items'],
            IndustryBusinessType::RESTAURANT, IndustryBusinessType::CAFE => ['restaurant or cafe interior', 'table layout', 'kitchen', 'staff', 'exact menu item presented as the actual dish'],
            IndustryBusinessType::HOTEL => ['hotel room', 'lobby', 'pool', 'spa', 'balcony', 'property exterior', 'property view'],
            IndustryBusinessType::DENTAL, IndustryBusinessType::HEALTHCARE => ['clinic environment', 'treatment room', 'dentist or staff', 'patient treatment', 'before/after', 'tooth or implant model'],
            IndustryBusinessType::REAL_ESTATE, IndustryBusinessType::PROPERTY_MANAGEMENT => ['specific listing', 'property interior or exterior', 'property view', 'agent'],
            IndustryBusinessType::AUTO_REPAIR => ['garage or workshop', 'service bay', 'technician', 'customer vehicle presented as real'],
            IndustryBusinessType::CAR_DEALERSHIP => ['dealership inventory', 'exact vehicle presented as available here', 'showroom'],
            IndustryBusinessType::DAYCARE => ['daycare facility', 'classroom', 'employees', 'children presented as enrolled customers'],
            IndustryBusinessType::EDUCATION_TRAINING => ['campus or classroom', 'instructor', 'students presented as enrolled'],
            default => $physical || $exact
                ? ['actual business premises or interior', 'staff identity', 'customers or patients as business reality', 'business signage or logo', 'branded fixtures', 'exact offering presented as real']
                : ['business signage or logo', 'staff identity', 'client/customer meeting presented as business reality'],
        };

        return [
            'risk' => $risk,
            'depiction_mode' => $exact || in_array($industry, $physicalVenue, true)
                ? 'DETAIL_GENERIC'
                : ($physical ? 'DETAIL_GENERIC' : 'CONCEPTUAL'),
            'environment_specificity' => in_array($industry, $physicalVenue, true) ? 'ABSTRACT' : 'GENERIC',
            'physical_premises' => $physical,
            'exact_offerings' => $exact,
            'allowed_objects' => [$detail],
            'allowed_people_context' => $industry === IndustryBusinessType::DENTAL
                ? 'generic smiling subject, tightly framed, not a patient and not inside the clinic'
                : 'none (generic lifestyle people only where the post is clearly conceptual)',
            'forbidden_extra' => $forbiddenExtra,
            'firewall_instruction' => 'Generic conceptual editorial marketing image only. '
                .'Do not depict the actual business premises, layout, furniture, venue views, employees, customers, exact products/menu items, signage, logo or any element that could be mistaken for the real business. '
                .'Composition stays tightly framed or abstract; location influences light, climate and season only, never a recognizable venue view.',
        ];
    }

    private function industryKeyForTenant(Tenant $tenant): ?string
    {
        $setting = IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->first();

        return $setting?->industry ?: null;
    }

    /**
     * @return array<string, mixed>
     */
    private function firewallSpecFor(string $policyGroup, ?string $industry): array
    {
        if ($industry !== null && $industry !== IndustryBusinessType::OTHER) {
            return $this->industryFirewallSpec($industry);
        }

        $groupMap = [
            'dental' => IndustryBusinessType::DENTAL,
            'restaurant' => IndustryBusinessType::RESTAURANT,
            'hospitality' => IndustryBusinessType::HOTEL,
            'real_estate' => IndustryBusinessType::REAL_ESTATE,
            'automotive' => IndustryBusinessType::AUTO_REPAIR,
        ];

        return $this->industryFirewallSpec($groupMap[$policyGroup] ?? IndustryBusinessType::OTHER);
    }

    /**
     * @param  array<string, string>  $concept
     * @param  array<string, mixed>  $firewall
     * @return array<string, string>
     */
    private function applyRealityFirewall(array $concept, string $policyGroup, array $firewall): array
    {
        $highRisk = ($firewall['risk'] ?? 'MODERATE') === 'HIGH'
            || ($firewall['physical_premises'] ?? false) === true
            || ($firewall['exact_offerings'] ?? false) === true;

        // Dental/healthcare concepts already stay in safe neutral human/close-up
        // territory (no clinic scenes); other physical-venue groups must move
        // to tightly framed generic detail so nothing looks like the business.
        if ($highRisk && $policyGroup !== 'dental') {
            $objects = (array) ($firewall['allowed_objects'] ?? []);
            $detail = (string) ($objects[0] ?? 'generic conceptual detail relevant to the post');
            $concept['subject'] = $detail;
            $concept['scene'] = 'a soft neutral or abstract background with no business environment';
            $concept['human_subject'] = $firewall['allowed_people_context'] ?? 'none';
            $concept['emotion'] = 'clean, calm, editorial and non-claiming';
            $concept['metaphor'] = 'a safe generic concept that never claims to show the real business, venue, staff, product or result';
        }

        $concept['depiction_mode'] = (string) ($firewall['depiction_mode'] ?? 'CONCEPTUAL');
        $concept['environment_specificity'] = (string) ($firewall['environment_specificity'] ?? 'NONE');
        $concept['business_reality_risk'] = (string) ($firewall['risk'] ?? 'MODERATE');
        $concept['allowed_objects'] = (string) implode(' | ', (array) ($firewall['allowed_objects'] ?? []));
        $concept['allowed_people_context'] = (string) ($firewall['allowed_people_context'] ?? 'none');
        $concept['firewall_instruction'] = (string) ($firewall['firewall_instruction'] ?? 'Generic conceptual image only; never claim business reality.').
            ' '.$this->policyGroupFirewallTail($policyGroup);

        return $concept;
    }

    private function policyGroupFirewallTail(string $policyGroup): string
    {
        return match ($policyGroup) {
            'dental' => 'No clinic, treatment room, dentist/staff, patient treatment, before/after, tooth or implant model.',
            'restaurant' => 'No restaurant/cafe interior, table layout, kitchen, staff or exact menu item; if a specific dish matters, real approved media is required.',
            'hospitality' => 'No hotel room, lobby, pool, spa, balcony, property exterior or property view; travel/relaxation concept only.',
            'real_estate' => 'No specific listing, property interior/exterior/view or agent; real listing media is required for a property-specific post.',
            'automotive' => 'No garage/workshop, service bay, technician or customer vehicle presented as real.',
            default => 'No business premises, staff, customers, exact products or results.',
        };
    }

    /**
     * Positive-first prompt direction: scene first, topic relation second,
     * prohibitions last.
     *
     * @param  array<string, string>  $concept
     * @param  array<string, mixed>  $profile
     */
    private function positiveDirection(array $concept, array $profile, string $abstractMood, bool $dental = false): string
    {
        $style = strtolower((string) ($profile['visual_style'] ?? 'Warm and professional'));
        $tone = strtolower((string) ($profile['image_tone'] ?? 'Natural and welcoming'));
        $peopleAvoid = ($profile['people_policy'] ?? '') === GreplioVisual::PEOPLE_AVOID;
        $human = (string) ($concept['human_subject'] ?? '');
        $subjectWord = $human === 'none'
            ? 'scene'
            : (str_contains($human, 'two ') || str_contains($human, ' and ') ? 'people' : 'person');
        $peopleNote = $peopleAvoid
            ? 'avoid people entirely; abstract or environmental imagery only, no people in the image.'
            : ($subjectWord === 'people'
                ? 'The people are generic editorial lifestyle subjects, not associated with the business, not inside business premises; no uniforms, no name badges, no branded clothing.'
                : ($subjectWord === 'scene'
                    ? ''
                    : 'The person is a generic editorial lifestyle subject, not associated with the business, not inside business premises; no uniforms, no name badges, no branded clothing.'));
        $location = filled($abstractMood) ? ' Location: '.$abstractMood.'.' : '';
        $firewallLine = (string) ($concept['firewall_instruction'] ?? '');

        return 'Show a high-end editorial lifestyle photograph of '.$concept['subject'].' in '.$concept['scene'].'. '
            .'The '.$subjectWord.' should feel '.$concept['emotion'].($dental ? ', with a natural realistic smile and believable healthy teeth (no extreme whitening, no oversized or synthetic teeth)' : '').'. '
            .'The overall feeling should be '.$style.', '.$tone.', suitable for a modern social media feed. '
            .'The image supports the social post by communicating '.$concept['metaphor'].' rather than depicting any real business premises, procedure, product or equipment. '
            .$peopleNote
            .$location
            .(filled($firewallLine) ? ' '.$firewallLine : '')
            .($dental
                ? ' Prohibitions: no medical operatory or treatment environment, no dental chair, no dental operatory, no treatment room, no reception, no dentist, no staff, no scrubs, no dental instruments, no tooth or implant model, no procedure, no x-ray, no medical monitor, no business signage, no logo, no written text, no before/after comparison.'
                : ' Prohibitions: no actual business premises, no staff identity, no invented product or exact asset, no business signage, no logo, no written text, no before/after comparison.');
    }

    /**
     * Translate a location into an abstract visual mood only. Literal city,
     * state, coastline and landmark references are never rendered into
     * prompts for ordinary service/education posts.
     *
     * @param  array<string, mixed>  $override
     * @return array{strength: string, mood: string}
     */
    private function abstractLocationMood(?Location $location, array $override, string $text, string $policyGroup): array
    {
        $strength = GreplioVisual::LOCATION_VISUAL_STRENGTH_SUBTLE;
        $explicitTopic = str_contains($text, 'festival') || str_contains($text, 'parade')
            || str_contains($text, 'community day') || str_contains($text, 'local event')
            || str_contains($text, 'neighborhood event') || str_contains($text, 'city celebration')
            || str_contains($text, 'downtown') || str_contains($text, 'main street');
        if ($explicitTopic && $policyGroup !== 'dental') {
            $strength = GreplioVisual::LOCATION_VISUAL_STRENGTH_EXPLICIT;
        }

        $region = $this->locationRegionText($location);
        $regionWords = array_values(array_filter(explode(' ', $region)));
        $warmClimateMatch = false;
        foreach (self::WARM_CLIMATE_TOKENS as $token) {
            if (str_contains($token, ' ') ? str_contains($region, $token) : in_array($token, $regionWords, true)) {
                $warmClimateMatch = true;
                break;
            }
        }

        $safeOverrideWords = [];
        foreach (['warm', 'bright', 'airy', 'sunny', 'light', 'daylight', 'contemporary', 'modern', 'soft'] as $word) {
            if (str_contains(mb_strtolower((string) ($override['environment'] ?? '')), $word) || str_contains($region, $word)) {
                $safeOverrideWords[] = $word;
            }
        }

        if ($strength === GreplioVisual::LOCATION_VISUAL_STRENGTH_EXPLICIT) {
            return [
                'strength' => $strength,
                'mood' => 'a lively generic community celebration outdoors with warm daylight',
            ];
        }

        $mood = match (true) {
            ! empty($safeOverrideWords) => 'subtle '.implode(', ', array_unique($safeOverrideWords)).' lifestyle feel',
            $warmClimateMatch => 'warm natural daylight, airy contemporary warm-climate lifestyle feel',
            default => 'soft natural daylight, contemporary everyday lifestyle feel',
        };

        return [
            'strength' => $strength,
            'mood' => $mood,
        ];
    }

    /**
     * Deterministic seasonal plan for one post.
     *
     * Season derivation order:
     * 1. explicit seasonal wording in the post topic;
     * 2. otherwise the actual scheduled/suggested post date mapped through
     *    the location hemisphere, when the post is seasonal content or has
     *    seasonal intent;
     * 3. otherwise season-neutral.
     *
     * Warm-climate locations keep winter imagery light (no snow, no heavy
     * winter clothing). The decor clause is human/lifestyle-first and never
     * names snow or autumn imagery for a winter post.
     *
     * @param  array<string, mixed>  $override
     * @return array{label: string, decor: string}
     */
    private function seasonPlanFor(LocationSeoSuggestion $post, ?Location $location, array $override, string $text): array
    {
        $lower = mb_strtolower($text);
        $key = $this->textSeasonKey($lower);
        $reference = $this->postReferenceDate($post);
        $seasonalIntent = str_contains($lower, 'seasonal')
            || str_contains($lower, 'festive')
            || str_contains($lower, 'celebration');

        if ($key === null && $reference !== null && ($seasonalIntent || $post->suggestion_type === 'seasonal_content')) {
            $key = $this->calendarSeasonKey((int) $reference->month, $this->locationHemisphere($location));
        }

        if ($key === null) {
            return ['label' => 'season-neutral', 'decor' => ''];
        }

        $warm = $this->locationIsWarmClimate($location, $override);

        return [
            'label' => $key.' seasonal',
            'decor' => $this->seasonalDecorForKey($key, $lower, $warm),
        ];
    }

    private function postReferenceDate(LocationSeoSuggestion $post): ?Carbon
    {
        $value = $post->scheduled_for ?? $post->suggested_posting_date ?? null;
        if ($value === null) {
            return null;
        }

        return $value instanceof Carbon
            ? $value
            : Carbon::parse((string) $value);
    }

    private function textSeasonKey(string $lower): ?string
    {
        if (str_contains($lower, 'christmas') || str_contains($lower, 'winter')) {
            return 'winter';
        }
        if (str_contains($lower, 'summer') || str_contains($lower, 'beach')) {
            return 'summer';
        }
        if (str_contains($lower, 'spring') || str_contains($lower, 'easter')) {
            return 'spring';
        }
        if (str_contains($lower, 'autumn') || str_contains($lower, 'fall') || str_contains($lower, 'halloween')) {
            return 'autumn';
        }
        if (str_contains($lower, 'thanksgiving')) {
            return 'autumn';
        }
        if (str_contains($lower, 'new year') || str_contains($lower, 'holiday')) {
            return 'winter';
        }

        return null;
    }

    private function calendarSeasonKey(int $month, string $hemisphere): string
    {
        $northern = [
            12 => 'winter', 1 => 'winter', 2 => 'winter',
            3 => 'spring', 4 => 'spring', 5 => 'spring',
            6 => 'summer', 7 => 'summer', 8 => 'summer',
            9 => 'autumn', 10 => 'autumn', 11 => 'autumn',
        ];
        $southern = [
            12 => 'summer', 1 => 'summer', 2 => 'summer',
            3 => 'autumn', 4 => 'autumn', 5 => 'autumn',
            6 => 'winter', 7 => 'winter', 8 => 'winter',
            9 => 'spring', 10 => 'spring', 11 => 'spring',
        ];

        return $hemisphere === 'southern'
            ? (string) ($southern[$month] ?? 'spring')
            : (string) ($northern[$month] ?? 'spring');
    }

    private function locationHemisphere(?Location $location): string
    {
        $country = mb_strtolower(trim((string) $this->resolvedLocationParts($location)['country']));
        $country = trim((string) (preg_replace('/\s+/u', ' ', $country) ?? $country));

        foreach (self::SOUTHERN_HEMISPHERE_TOKENS as $token) {
            if ($country === $token) {
                return 'southern';
            }
        }

        return 'northern';
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function locationIsWarmClimate(?Location $location, array $override): bool
    {
        $region = $this->locationRegionText($location);
        $regionWords = array_values(array_filter(explode(' ', $region)));

        foreach (self::WARM_CLIMATE_TOKENS as $token) {
            if (str_contains($token, ' ') ? str_contains($region, $token) : in_array($token, $regionWords, true)) {
                return true;
            }
        }

        $environment = mb_strtolower((string) ($override['environment'] ?? ''));
        foreach (['warm', 'tropical', 'sunny', 'subtropical'] as $word) {
            if (str_contains($environment, $word)) {
                return true;
            }
        }

        return false;
    }

    private function locationRegionText(?Location $location): string
    {
        $parts = $this->resolvedLocationParts($location);
        $region = strtolower(trim(implode(' ', array_filter([
            $parts['city'],
            $parts['state'],
            $parts['country'],
        ]))));

        return trim((string) (preg_replace('/\s+/u', ' ', $region) ?? $region));
    }

    /**
     * Authoritative visual location context. Trust order: current Google
     * profile/external identity structured components -> legacy city columns.
     * Never adds an external geocode call.
     *
     * @return array{city: string, state: string, country: string}
     */
    private function resolvedLocationParts(?Location $location): array
    {
        $fallback = [
            'city' => (string) ($location?->city ?? ''),
            'state' => (string) ($location?->state ?? ''),
            'country' => (string) ($location?->country ?? ''),
        ];

        if ($location === null) {
            return $fallback;
        }

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->orderByDesc('last_verified_at')
            ->first();

        if ($identity === null || ! is_array($identity->metadata)) {
            return $fallback;
        }

        $components = collect($identity->metadata['address_components'] ?? []);
        $pick = static fn (string $type): string => (string) ($components
            ->first(fn (array $c): bool => in_array($type, $c['types'] ?? [], true))['long_name']
            ?? '');

        $city = $pick('locality');
        if ($city === '') {
            $city = (string) ($components
                ->first(fn (array $c): bool => in_array('sublocality_level_1', $c['types'] ?? [], true))['long_name']
                ?? '');
        }
        $state = $pick('administrative_area_level_1');
        $country = $pick('country');

        return [
            'city' => $city !== '' ? $city : $fallback['city'],
            'state' => $state !== '' ? $state : $fallback['state'],
            'country' => $country !== '' ? $country : $fallback['country'],
        ];
    }

    private function seasonalDecorForKey(string $key, string $lower, bool $warm): string
    {
        $holiday = str_contains($lower, 'christmas')
            || str_contains($lower, 'holiday')
            || str_contains($lower, 'new year')
            || str_contains($lower, 'festive');

        return match ($key) {
            'winter' => match (true) {
                $warm && $holiday => 'subtle winter seasonal holiday decor in a light airy warm-climate interpretation — understated accents around the human lifestyle moment, no heavy winter clothing or cold-weather props',
                $warm => 'subtle winter seasonal styling in a light airy warm-climate interpretation — cozy understated accents around the human lifestyle moment, no heavy winter clothing or cold-weather props',
                $holiday => 'subtle winter seasonal holiday decor — understated evergreen accents and warm festive light around the human lifestyle moment',
                default => 'subtle winter seasonal styling — cozy understated accents and warm soft light around the human lifestyle moment',
            },
            'autumn' => 'subtle autumn seasonal decor — warm seasonal tones and soft natural leaves around the human lifestyle moment',
            'spring' => 'subtle spring seasonal accents — fresh soft blossoms and bright airy daylight around the human lifestyle moment',
            'summer' => 'subtle summer seasonal energy — fresh outdoor daylight and relaxed warmth around the human lifestyle moment',
            default => 'subtle seasonal accents around the human lifestyle moment',
        };
    }

    private function sanitizeTopic(string $text): string
    {
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/u', '', $text) ?? $text;
        $text = preg_replace('/\+?[0-9][0-9 ()-]{6,}[0-9]/u', '', $text) ?? $text;
        $text = preg_replace('/\b\d+\s+[A-Za-z.\- ]{2,60}\b(Street|St|Avenue|Ave|Boulevard|Blvd|Road|Rd|Drive|Dr|Lane|Ln|Main)\b/i', '', $text) ?? $text;
        $text = preg_replace('/(?:for|at|with)\s+[A-Z][A-Za-z]+(?:\s+[A-Z][A-Za-z]+)?/u', '', $text) ?? $text;

        $firstSentence = preg_split('/[.!?](?:\s|$)/u', trim($text))[0] ?? '';
        $firstSentence = preg_replace('/\s*[—–].*$/u', '', (string) $firstSentence) ?? $firstSentence;
        $firstSentence = preg_replace('/(call|book|learn more|contact us|schedule).*$/iu', '', (string) $firstSentence) ?? $firstSentence;

        return Str::limit(trim((string) $firstSentence), 120, '');
    }
}
