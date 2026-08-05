<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LocationSeoSuggestionQueueService
{
    /**
     * Return curated default queue suggestion IDs for a tenant.
     *
     * Rules per location:
     * - Max 1 profile_optimization (prefer critical, OpenAI, latest)
     * - Max 1 content post (google_post or review_driven_content, prefer OpenAI, latest)
     * - Max 1 photo (prefer OpenAI, latest)
     * - Max 1 verification item (seasonal/local_event/offer/event/product_service, with quality checks)
     * - Local events without source_event_date excluded from default queue
     * - Generic local event titles excluded
     * - No duplicate action labels per location
     *
     * @return array<int, int>
     */
    public function getDefaultQueueIds(int $tenantId, bool $latestRunOnly = true): array
    {
        $query = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['suggested', 'planned']);

        if ($latestRunOnly) {
            $maxDate = (clone $query)->max('generated_at');
            if ($maxDate !== null) {
                $query->whereDate('generated_at', '>=', Carbon::parse($maxDate)->startOfDay());
            }
        }

        $all = $query->with(['location'])->get();

        $ids = [];

        foreach ($all->groupBy('location_id') as $locationId => $locationGroup) {
            $ids = array_merge($ids, $this->pickBestForLocation($locationGroup));
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $group
     * @return array<int, int>
     */
    private function pickBestForLocation(Collection $group): array
    {
        $ids = [];
        $seenActions = [];

        // Bucket 1: Profile optimization — consolidate into one
        $profiles = $group->where('suggestion_type', 'profile_optimization');
        if ($profiles->isNotEmpty()) {
            $best = $this->rankAndPick($profiles);
            if ($best !== null) {
                $ids[] = $best->id;
                $seenActions[] = 'profile';
            }
        }

        // Bucket 2: Content post (google_post or review_driven_content)
        $content = $group->whereIn('suggestion_type', ['google_post', 'review_driven_content'])
            ->filter(fn (LocationSeoSuggestion $s): bool => filled($s->suggested_post_text));
        if ($content->isNotEmpty()) {
            $best = $this->rankAndPick($content, preferTypes: ['review_driven_content', 'google_post']);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        // Bucket 3: Photo
        $photos = $group->where('suggestion_type', 'photo');
        if ($photos->isNotEmpty()) {
            $best = $this->rankAndPick($photos);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        // Bucket 4: Verification item — strict quality
        $verify = $group->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])
            ->filter(function (LocationSeoSuggestion $s): bool {
                // Exclude local events without date
                if ($s->suggestion_type === 'local_event_content' && blank($s->source_event_date)) {
                    return false;
                }

                // Exclude generic local event titles
                if ($s->suggestion_type === 'local_event_content' && in_array($s->source_event_title, [
                    'Events', 'Calendar', 'Event Listings', 'Upcoming Public Events', "What's Happening",
                ], true)) {
                    return false;
                }

                return true;
            });

        if ($verify->isNotEmpty()) {
            $best = $this->rankAndPick($verify);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        return $ids;
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $candidates
     * @param  array<int, string>  $preferTypes
     */
    private function rankAndPick(Collection $candidates, array $preferTypes = []): ?LocationSeoSuggestion
    {
        if ($candidates->isEmpty()) {
            return null;
        }

        return $candidates
            ->sort(function (LocationSeoSuggestion $a, LocationSeoSuggestion $b) use ($preferTypes): int {
                // 1. OpenAI before fallback
                $aIsOai = str_starts_with((string) $a->ai_provider, 'openai') ? 0 : 1;
                $bIsOai = str_starts_with((string) $b->ai_provider, 'openai') ? 0 : 1;
                if ($aIsOai !== $bIsOai) {
                    return $aIsOai <=> $bIsOai;
                }

                // 2. Preferred types first
                if ($preferTypes !== []) {
                    $aTypeRank = array_search($a->suggestion_type, $preferTypes, true);
                    $bTypeRank = array_search($b->suggestion_type, $preferTypes, true);
                    $aTypeRank = $aTypeRank === false ? 999 : $aTypeRank;
                    $bTypeRank = $bTypeRank === false ? 999 : $bTypeRank;
                    if ($aTypeRank !== $bTypeRank) {
                        return $aTypeRank <=> $bTypeRank;
                    }
                }

                // 3. Priority: critical > high > medium > low
                $prio = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
                $aP = $prio[$a->priority] ?? 4;
                $bP = $prio[$b->priority] ?? 4;
                if ($aP !== $bP) {
                    return $aP <=> $bP;
                }

                // 4. Latest first
                return $b->generated_at?->timestamp <=> $a->generated_at?->timestamp;
            })
            ->first();
    }

    /**
     * Consolidated profile action label for a location.
     * Combines multiple missing fields into one label.
     *
     * @param  Collection<int, LocationSeoSuggestion>  $profileSuggestions
     */
    public function consolidatedProfileActionLabel(Collection $profileSuggestions): ?string
    {
        if ($profileSuggestions->isEmpty()) {
            return null;
        }

        $fields = $this->detectMissingFields($profileSuggestions);

        if (empty($fields)) {
            return __('Complete missing Google Business Profile details');
        }

        if (count($fields) === 1) {
            return self::fieldLabel(reset($fields));
        }

        if (count($fields) === 2) {
            return __('Add :first and :second to Google Business Profile', [
                'first' => self::fieldName(reset($fields)),
                'second' => self::fieldName(end($fields)),
            ]);
        }

        $last = array_pop($fields);
        $list = implode(', ', array_map(fn ($f) => self::fieldName($f), $fields));

        return __('Add :list, and :last to Google Business Profile', [
            'list' => $list,
            'last' => self::fieldName($last),
        ]);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     * @return array<int, string>
     */
    private function detectMissingFields(Collection $suggestions): array
    {
        $detected = [];
        $seen = [];

        foreach ($suggestions as $s) {
            $title = str($s->title)->lower()->ascii()->toString();
            $evidence = (array) ($s->evidence ?? []);

            foreach ($evidence as $row) {
                $detail = str((string) ($row['detail'] ?? ''))->lower()->ascii()->toString();
                foreach (self::fieldPatterns() as $field => $patterns) {
                    if (! isset($seen[$field]) && $this->matchesAny($detail, $patterns)) {
                        $detected[] = $field;
                        $seen[$field] = true;
                    }
                }
            }

            foreach (self::fieldPatterns() as $field => $patterns) {
                if (! isset($seen[$field]) && $this->matchesAny($title, $patterns)) {
                    $detected[] = $field;
                    $seen[$field] = true;
                }
            }
        }

        $order = ['website', 'phone', 'hours', 'address', 'business description', 'business categories', 'main image', 'photo'];
        usort($detected, fn (string $a, string $b): int => array_search($a, $order) <=> array_search($b, $order));

        return $detected;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(string $haystack, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function fieldPatterns(): array
    {
        return [
            'website' => ['website', 'site', 'site web'],
            'phone' => ['phone', 'telefon', 'numar de telefon', 'nr. telefon'],
            'hours' => ['hours', 'program', 'ore', 'orar', 'functionare', 'orar de functionare'],
            'address' => ['address', 'adresa'],
            'business description' => ['description', 'descriere', 'descrierea afacerii'],
            'business categories' => ['categories', 'categorie', 'categorii'],
            'main image' => ['logo', 'main image', 'identitate vizuala', 'imagine principala'],
            'photo' => ['photo', 'photos', 'fotografii', 'poze', 'image', 'imagine'],
        ];
    }

    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'website' => __('Add website to Google Business Profile'),
            'phone' => __('Add phone number to Google Business Profile'),
            'hours' => __('Add business hours to Google Business Profile'),
            'address' => __('Add address to Google Business Profile'),
            'business description' => __('Add business description to Google Business Profile'),
            'business categories' => __('Add business categories to Google Business Profile'),
            'main image' => __('Add a logo or main image to Google Business Profile'),
            'photo' => __('Add photos to Google Business Profile'),
            default => __('Complete missing Google Business Profile details'),
        };
    }

    public static function fieldName(string $field): string
    {
        return match ($field) {
            'website' => __('website'),
            'phone' => __('phone number'),
            'hours' => __('business hours'),
            'address' => __('address'),
            'business description' => __('business description'),
            'business categories' => __('business categories'),
            'main image' => __('logo'),
            'photo' => __('photos'),
            default => __('profile details'),
        };
    }
}
