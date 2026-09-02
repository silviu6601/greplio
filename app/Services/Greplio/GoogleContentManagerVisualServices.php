<?php

namespace App\Services\Greplio;

use App\Constants\GreplioVisual;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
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
                'preferred' => ['natural smiling adults', 'friendly lifestyle imagery', 'clean wellness aesthetic', 'oral-health abstract/detail imagery', 'family context where appropriate'],
                'avoid' => ['fake clinic exterior or interior', 'fake dentist or staff', 'patient treatment scenes', 'graphic procedure close-ups', 'before/after imagery', 'unrealistic perfect teeth', 'medical outcome implication', 'generated business signage or logo'],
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
        $season = $this->seasonHint($text, $override['environment'] ?? '');
        $people = $profile['people_policy'] === GreplioVisual::PEOPLE_AVOID ? 'no people; abstract or environmental imagery only' : 'generic lifestyle subjects allowed; never imply they are customers, patients, staff or the owner';

        $forbidden = array_values(array_unique(array_merge([
            'actual business premises or interior',
            'actual staff or customers',
            'business signage',
            'logo or brand mark',
            'readable text, numbers, prices or CTA buttons',
            'before/after or guaranteed-result imagery',
        ], $policy['avoid'], array_map('strval', $profile['avoid_list']))));

        $structured = [
            'subject' => $policy['preferred'][0] ?? 'clean natural lifestyle imagery',
            'visual_style' => $profile['visual_style'],
            'composition' => $profile['preferred_composition'],
            'business_mood' => $profile['image_tone'],
            'location_mood' => $override['enabled'] ? trim(implode(' ', array_filter([
                $override['mood'],
                $override['environment'],
                $override['notes'],
            ]))) : '',
            'season' => $season,
            'people_policy' => $people,
            'people' => $profile['people_policy'],
            'specificity_level' => GreplioVisual::SPECIFICITY_LEVEL_BUSINESS_LOCATION_MOOD,
            'specificity_ceiling' => 'industry/business/location mood only; never actual premises, staff, products or results',
            'forbidden_elements' => $forbidden,
            'safety_notes' => 'editorial/conceptual marketing artwork only; no documentary photo of a real business',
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

        return sha1(json_encode([
            'text' => sha1($text),
            'profile_key' => $profile['profile_key'],
            'visual_style' => $profile['visual_style'],
            'people_policy' => $profile['people_policy'],
            'ai_policy' => $profile['ai_image_policy'],
            'location_mood' => $override['enabled'] ? ($override['mood'].'|'.$override['environment']) : '',
            'vertical_group' => $policy['group'],
            'business_type' => Str::lower($businessType),
            'model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-1'),
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * One deterministic visual-direction sentence used by the existing image
     * generator. Preserves prior rooftop/review/dental heuristics so existing
     * Google Post image behavior stays stable while adding profile context.
     */
    public function visualDirection(LocationSeoSuggestion $post, Tenant $tenant): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $post->tenant_id)
            ->where('location_id', $post->location_id)
            ->latest('synced_at')
            ->first();
        $category = mb_strtolower((string) ($snapshot?->primary_category ?: ($snapshot?->additional_categories[0] ?? '')));
        $text = mb_strtolower((string) $post->suggested_post_text);
        /** @var Location|null $location */
        $location = $post->location;
        $city = (string) ($location?->city ?? '');

        if (str_contains($text, 'rooftop') || str_contains($text, 'skyline') || str_contains($text, 'city lights') || str_contains($category, 'rooftop')) {
            $direction = 'upscale rooftop-evening editorial concept evoking city lights at dusk, rooftop lounge hospitality and a cocktail-glass atmosphere; atmospheric and tasteful, never a documentary photo of a specific venue';
        } elseif (
            str_contains($text, 'feedback')
            || str_contains($text, 'review')
            || str_contains($text, 'păreri')
            || str_contains($text, 'experiență')
            || str_contains($text, 'opinie')
        ) {
            $direction = 'warm hospitality concept: a softly lit table with elegant tableware and a small blank note card, evoking genuine customer feedback and a welcoming atmosphere; no readable text, no faces';
        } elseif (str_contains($category, 'clinic') || str_contains($category, 'dental') || str_contains($category, 'medical')) {
            $direction = 'clean, professional, reassuring healthcare concept without clinical detail; no patients, no medical claims, no before/after imagery';
        } else {
            $direction = 'professional, category-appropriate atmospheric concept with warm natural light';
        }

        $profile = $this->businessProfile($tenant);
        if (filled($profile['visual_style']) && $profile['visual_style'] !== 'Warm and professional') {
            $direction .= ', '.strtolower((string) $profile['visual_style']);
        }
        if (filled($profile['image_tone'])) {
            $direction .= ', '.strtolower((string) $profile['image_tone']);
        }

        if ($location !== null) {
            $override = $this->locationOverride($location);
            if ($override['enabled'] && filled($override['mood'])) {
                $direction .= ', subtly reflecting a '.strtolower((string) $override['mood']).' location mood';
            }
        }

        if ($profile['people_policy'] === GreplioVisual::PEOPLE_AVOID) {
            $direction .= '; avoid people entirely, use abstract or environmental imagery instead';
        }

        if ($city !== '' && ! str_contains($direction, $city)) {
            $direction .= ", tastefully evoking {$city}";
        }

        return $direction;
    }

    private function seasonHint(string $text, string $environment): string
    {
        $lower = mb_strtolower($text);
        $season = match (true) {
            str_contains($lower, 'christmas'), str_contains($lower, 'holiday'), str_contains($lower, 'winter') => 'winter seasonal',
            str_contains($lower, 'summer'), str_contains($lower, 'beach') => 'summer seasonal',
            str_contains($lower, 'spring'), str_contains($lower, 'easter') => 'spring seasonal',
            str_contains($lower, 'autumn'), str_contains($lower, 'fall'), str_contains($lower, 'halloween') => 'autumn seasonal',
            default => 'season-neutral',
        };

        if ($season !== 'season-neutral' && str_contains(mb_strtolower($environment), 'warm')) {
            return $season.'; light warm-weather styling without snow or heavy cold-weather imagery';
        }

        return $season;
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
