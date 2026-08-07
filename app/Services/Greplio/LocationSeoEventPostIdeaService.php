<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoEventPostIdea;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * V3 aggregated post idea service.
 *
 * Groups many raw event opportunities into a small set of Brand Voice-aware
 * post ideas. The user sees curated marketing copy, not raw data rows.
 */
class LocationSeoEventPostIdeaService
{
    public const DEFAULT_MAX_IDEAS = 12;

    public const MAX_IDEAS_PER_LOCATION = 3;

    public const THEME_LOCAL_CONCERTS = 'local_concerts';

    public const THEME_NIGHTLIFE_PLANS = 'nightlife_plans';

    public const THEME_LOCAL_FESTIVALS = 'local_festivals';

    public const THEME_SPORTS_WATCH = 'sports_watch';

    public const THEME_ROOFTOP_EVENING = 'rooftop_evening';

    public const THEME_WEEKEND_PLANS = 'weekend_plans';

    public const THEME_SEASONAL_BAR_PUB = 'seasonal_bar_pub';

    public const THEME_LOCAL_EVENTS_GENERAL = 'local_events_general';

    public const THEME_NOT_SUITABLE = 'not_suitable';

    /**
     * Themes suitable for Bar/Pub. Others are hidden for bar_pub tenants.
     */
    public const BAR_PUB_THEMES = [
        self::THEME_LOCAL_CONCERTS,
        self::THEME_NIGHTLIFE_PLANS,
        self::THEME_LOCAL_FESTIVALS,
        self::THEME_SPORTS_WATCH,
        self::THEME_ROOFTOP_EVENING,
        self::THEME_WEEKEND_PLANS,
        self::THEME_SEASONAL_BAR_PUB,
        self::THEME_LOCAL_EVENTS_GENERAL,
    ];

    /**
     * Themes/patterns that should be hidden for Bar/Pub.
     */
    public const BAR_PUB_HIDDEN_PATTERNS = [
        'back to school', 'children', 'kids', 'school', 'classroom',
        'parent-teacher', 'medical', 'doctor', 'dental', 'clinic',
        'legal', 'government', 'conference', 'seminar', 'workshop',
        'toddler', 'baby', 'pediatric',
    ];

    /**
     * Generate aggregated post ideas for a tenant.
     *
     * @return array{ideas: array, stats: array}
     */
    public function generateIdeas(int $tenantId, array $options = []): array
    {
        $tenant = Tenant::with(['brandVoiceSetting', 'industryOnboardingSetting'])->findOrFail($tenantId);
        $industry = $tenant->industryOnboardingSetting?->industry ?? 'other';
        $brandVoice = $tenant->brandVoiceSetting;

        $opportunities = $this->loadEligibleOpportunities($tenantId);
        $grouped = $this->groupByLocationAndTheme($opportunities, $industry);
        $filtered = $this->filterSuitableGroups($grouped, $industry);

        $ideas = [];
        $perLocation = [];

        foreach ($filtered as $locationId => $themes) {
            $location = Location::find($locationId);
            if ($location === null) {
                continue;
            }
            $perLocation[$locationId] = 0;

            foreach ($themes as $theme => $sources) {
                if ($perLocation[$locationId] >= self::MAX_IDEAS_PER_LOCATION) {
                    break;
                }
                if (count($ideas) >= self::DEFAULT_MAX_IDEAS) {
                    break;
                }

                $idea = $this->buildIdea($tenant, $location, $theme, $sources, $brandVoice, $industry);
                if ($idea !== null) {
                    $ideas[] = $idea;
                    $perLocation[$locationId]++;
                }
            }

            if (count($ideas) >= self::DEFAULT_MAX_IDEAS) {
                break;
            }
        }

        $dryRun = $options['dry_run'] ?? false;
        if (! $dryRun) {
            $this->persistIdeas($tenantId, $ideas, $options);
        }

        return [
            'ideas' => $ideas,
            'stats' => [
                'total_raw_opportunities' => $opportunities->count(),
                'total_ideas_generated' => count($ideas),
                'themes_found' => $this->collectThemeCounts($filtered),
                'not_suitable_count' => $this->countNotSuitable($grouped),
                'locations_with_ideas' => count($perLocation),
            ],
        ];
    }

    /**
     * Get persisted post ideas for a tenant (default visible only).
     */
    public function getDefaultIdeas(int $tenantId): Collection
    {
        return LocationSeoEventPostIdea::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('dismissed_at')
            ->whereNotIn('theme', [self::THEME_NOT_SUITABLE])
            ->with('location')
            ->orderByDesc('generated_at')
            ->limit(self::DEFAULT_MAX_IDEAS)
            ->get();
    }

    /**
     * Load eligible raw opportunities (canonical, not hidden/skipped/historical).
     */
    private function loadEligibleOpportunities(int $tenantId): Collection
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->whereNotIn('owner_action_v2', ['skip', 'historical'])
            ->whereNotNull('location_id')
            ->with('location')
            ->get();
    }

    /**
     * Group opportunities by location then by theme.
     *
     * @return array<int, array<string, Collection>>
     */
    private function groupByLocationAndTheme(Collection $opportunities, string $industry): array
    {
        $grouped = [];

        foreach ($opportunities as $opp) {
            $theme = $this->classifyTheme($opp, $industry);
            if (! isset($grouped[$opp->location_id])) {
                $grouped[$opp->location_id] = [];
            }
            if (! isset($grouped[$opp->location_id][$theme])) {
                $grouped[$opp->location_id][$theme] = collect();
            }
            $grouped[$opp->location_id][$theme]->push($opp);
        }

        return $grouped;
    }

    /**
     * Classify an opportunity into a theme.
     */
    private function classifyTheme(LocationSeoEventOpportunity $opp, string $industry): string
    {
        $title = strtolower($opp->title ?? '');
        $summary = strtolower($opp->summary ?? '');
        $source = strtolower($opp->source_domain ?? '');
        $text = $title.' '.$summary.' '.$source;

        // Check for not-suitable patterns first
        foreach (self::BAR_PUB_HIDDEN_PATTERNS as $pattern) {
            if (str_contains($text, $pattern)) {
                return self::THEME_NOT_SUITABLE;
            }
        }

        // Concert / live music
        if ($this->matchesAny($text, ['concert', 'live music', 'band', 'gig', 'showcase', 'open mic', 'dj'])) {
            return self::THEME_LOCAL_CONCERTS;
        }

        // Nightlife
        if ($this->matchesAny($text, ['nightlife', 'night out', 'club', 'bar hop', 'happy hour', 'late night'])) {
            return self::THEME_NIGHTLIFE_PLANS;
        }

        // Festivals
        if ($this->matchesAny($text, ['festival', 'fair', 'carnival', 'parade', 'street fair', 'block party'])) {
            return self::THEME_LOCAL_FESTIVALS;
        }

        // Sports
        if ($this->matchesAny($text, ['sports', 'game', 'match', 'tournament', 'playoff', 'championship', 'watch party'])) {
            return self::THEME_SPORTS_WATCH;
        }

        // Rooftop / evening / skyline
        if ($this->matchesAny($text, ['rooftop', 'skyline', 'sunset', 'evening', 'view'])) {
            return self::THEME_ROOFTOP_EVENING;
        }

        // Weekend
        if ($this->matchesAny($text, ['weekend', 'saturday', 'sunday', 'weekend plans'])) {
            return self::THEME_WEEKEND_PLANS;
        }

        // Seasonal
        if ($this->matchesAny($text, ['summer', 'winter', 'fall', 'spring', 'holiday', 'seasonal'])) {
            return self::THEME_SEASONAL_BAR_PUB;
        }

        // Default: general local events
        return self::THEME_LOCAL_EVENTS_GENERAL;
    }

    /**
     * Filter out not_suitable themes and non-Bar/Pub themes for bar_pub tenants.
     */
    private function filterSuitableGroups(array $grouped, string $industry): array
    {
        $filtered = [];

        foreach ($grouped as $locationId => $themes) {
            foreach ($themes as $theme => $sources) {
                if ($theme === self::THEME_NOT_SUITABLE) {
                    continue;
                }
                if ($industry === 'bar_pub' && ! in_array($theme, self::BAR_PUB_THEMES, true)) {
                    continue;
                }
                if (! isset($filtered[$locationId])) {
                    $filtered[$locationId] = [];
                }
                $filtered[$locationId][$theme] = $sources;
            }
        }

        return $filtered;
    }

    /**
     * Build a single aggregated post idea from a group of sources.
     */
    private function buildIdea(
        Tenant $tenant,
        Location $location,
        string $theme,
        Collection $sources,
        $brandVoice,
        string $industry,
    ): ?array {
        $isSourcePage = $sources->contains(fn ($s) => $s->event_record_type === 'event_source_page');
        $needsSourceCheck = $isSourcePage;

        $domains = $sources->pluck('source_domain')->unique()->filter()->values()->toArray();
        $opportunityIds = $sources->pluck('id')->unique()->values()->toArray();
        $sourceCount = count($opportunityIds);

        if ($sourceCount === 0) {
            return null;
        }

        $themeLabel = $this->themeLabel($theme);
        $businessType = $industry;
        $tone = $brandVoice?->tone ?? 'calm-warm-casual-professional';
        $locationName = $location->name ?? 'your area';

        // Build draft text, title, CTA based on theme
        $title = $this->buildTitle($themeLabel, $locationName);
        $draftText = $this->buildDraftText($theme, $locationName, $businessType);
        $shortText = Str::limit($draftText, 120);
        $cta = $this->buildCta($theme);
        $photoBrief = $this->buildPhotoBrief($theme, $locationName);
        $whyThisHelps = $this->buildWhyThisHelps($theme, $businessType, $locationName);
        $whatToVerify = $this->buildWhatToVerify($isSourcePage, $theme);

        $ideaKey = "{$tenant->id}-{$location->id}-{$theme}-".substr(md5(implode(',', $opportunityIds)), 0, 8);

        return [
            'idea_key' => $ideaKey,
            'location_id' => $location->id,
            'location_name' => $locationName,
            'theme' => $theme,
            'title' => $title,
            'draft_status' => 'draft',
            'suggested_post_text' => $draftText,
            'suggested_post_short_text' => $shortText,
            'suggested_cta' => $cta,
            'suggested_photo_brief' => $photoBrief,
            'why_this_helps' => $whyThisHelps,
            'what_to_verify' => $whatToVerify,
            'source_count' => $sourceCount,
            'source_domains' => $domains,
            'source_opportunity_ids' => $opportunityIds,
            'needs_source_check' => $needsSourceCheck,
            'brand_voice_business_type' => $businessType,
            'brand_voice_tone' => $tone,
            'quality_flags' => $isSourcePage ? ['source_page_based', 'verify_before_publishing'] : ['verify_before_publishing'],
            'generated_at' => now()->toISOString(),
            'metadata' => [
                'v3_aggregated' => true,
                'sources_are_event_source_pages' => $isSourcePage,
            ],
        ];
    }

    private function buildTitle(string $themeLabel, string $locationName): string
    {
        return match ($themeLabel) {
            'Local concerts' => "Live music & concert plans near {$locationName}",
            'Nightlife plans' => "Evening plans around {$locationName} nightlife",
            'Local festivals' => "Festival season plans near {$locationName}",
            'Sports watch' => "Game day plans near {$locationName}",
            'Rooftop & evening' => "Rooftop evening plans near {$locationName}",
            'Weekend plans' => "Weekend plans around {$locationName}",
            'Seasonal' => "Seasonal events near {$locationName}",
            default => "Local event plans near {$locationName}",
        };
    }

    private function buildDraftText(string $theme, string $locationName, string $businessType): string
    {
        $intro = $this->themeIntro($theme, $locationName);
        $pivot = $businessType === 'bar_pub'
            ? 'Stop by for a drink before or after your plans. '
            : 'Visit us before or after your plans. ';
        $safeClose = 'Check our current hours before visiting.';

        return "{$intro} {$pivot}{$safeClose}";
    }

    private function themeIntro(string $theme, string $locationName): string
    {
        return match ($theme) {
            self::THEME_LOCAL_CONCERTS => "Planning an evening around live music and concerts near {$locationName}?",
            self::THEME_NIGHTLIFE_PLANS => "Looking for nightlife plans around {$locationName}?",
            self::THEME_LOCAL_FESTIVALS => "Festival season brings great energy near {$locationName}.",
            self::THEME_SPORTS_WATCH => "Game day plans in the {$locationName} area?",
            self::THEME_ROOFTOP_EVENING => "Evening plans with skyline views near {$locationName}?",
            self::THEME_WEEKEND_PLANS => "Making weekend plans around {$locationName}?",
            self::THEME_SEASONAL_BAR_PUB => "Seasonal events bring fresh energy near {$locationName}.",
            default => "Local events and plans around {$locationName}?",
        };
    }

    private function buildCta(string $theme): string
    {
        return match ($theme) {
            self::THEME_LOCAL_CONCERTS, self::THEME_NIGHTLIFE_PLANS => 'Plan your night out',
            self::THEME_SPORTS_WATCH => 'Join us for game day',
            self::THEME_ROOFTOP_EVENING => 'Visit us this evening',
            default => 'Stop by today',
        };
    }

    private function buildPhotoBrief(string $theme, string $locationName): string
    {
        return match ($theme) {
            self::THEME_LOCAL_CONCERTS => "Evening photo of the venue interior or bar setup near {$locationName}",
            self::THEME_NIGHTLIFE_PLANS => "Atmospheric night photo of drinks or social scene near {$locationName}",
            self::THEME_ROOFTOP_EVENING => "Rooftop or evening skyline view near {$locationName}",
            default => "Warm interior or drink photo near {$locationName}",
        };
    }

    private function buildWhyThisHelps(string $theme, string $businessType, string $locationName): string
    {
        if ($businessType === 'bar_pub') {
            return match ($theme) {
                self::THEME_LOCAL_CONCERTS => "Fits a bar/pub near {$locationName} because live music and concert crowds often look for pre- and post-event drinks.",
                self::THEME_NIGHTLIFE_PLANS => "Fits a bar/pub near {$locationName} because nightlife plans naturally include drinks and social stops.",
                self::THEME_LOCAL_FESTIVALS => "Fits a bar/pub near {$locationName} because festival visitors often want a drink stop before or after.",
                self::THEME_SPORTS_WATCH => "Fits a bar/pub near {$locationName} because game days drive traffic to bars for watch parties and post-game drinks.",
                self::THEME_ROOFTOP_EVENING => "Fits a bar/pub near {$locationName} because rooftop and evening views pair naturally with drinks and social visits.",
                default => "Fits a bar/pub near {$locationName} because local events drive evening foot traffic and social plans.",
            };
        }

        return "Local events near {$locationName} bring potential customers to your area — this post connects your business to that traffic.";
    }

    private function buildWhatToVerify(bool $isSourcePage, string $theme): string
    {
        $base = 'Confirm current business hours before posting. ';

        if ($isSourcePage) {
            return $base.'These ideas are based on general local event sources — do not claim a specific event name or date unless you have verified it directly.';
        }

        return $base.'Verify the timing of any seasonal or event references before publishing.';
    }

    private function themeLabel(string $theme): string
    {
        return match ($theme) {
            self::THEME_LOCAL_CONCERTS => 'Local concerts',
            self::THEME_NIGHTLIFE_PLANS => 'Nightlife plans',
            self::THEME_LOCAL_FESTIVALS => 'Local festivals',
            self::THEME_SPORTS_WATCH => 'Sports watch',
            self::THEME_ROOFTOP_EVENING => 'Rooftop & evening',
            self::THEME_WEEKEND_PLANS => 'Weekend plans',
            self::THEME_SEASONAL_BAR_PUB => 'Seasonal',
            default => 'Local events',
        };
    }

    private function matchesAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function persistIdeas(int $tenantId, array $ideas, array $options): void
    {
        $overwrite = $options['overwrite_safe'] ?? false;

        foreach ($ideas as $idea) {
            $existing = LocationSeoEventPostIdea::query()
                ->where('tenant_id', $tenantId)
                ->where('idea_key', $idea['idea_key'])
                ->first();

            if ($existing !== null) {
                if ($overwrite && $existing->status === 'draft') {
                    $existing->update([
                        'suggested_post_text' => $idea['suggested_post_text'],
                        'suggested_post_short_text' => $idea['suggested_post_short_text'],
                        'suggested_cta' => $idea['suggested_cta'],
                        'suggested_photo_brief' => $idea['suggested_photo_brief'],
                        'why_this_helps' => $idea['why_this_helps'],
                        'what_to_verify' => $idea['what_to_verify'],
                        'source_opportunity_ids' => $idea['source_opportunity_ids'],
                        'source_domains' => $idea['source_domains'],
                        'source_count' => $idea['source_count'],
                        'generated_at' => now(),
                    ]);
                }

                continue;
            }

            LocationSeoEventPostIdea::create([
                'tenant_id' => $tenantId,
                'location_id' => $idea['location_id'],
                'idea_key' => $idea['idea_key'],
                'theme' => $idea['theme'],
                'title' => $idea['title'],
                'status' => 'draft',
                'suggested_post_text' => $idea['suggested_post_text'],
                'suggested_post_short_text' => $idea['suggested_post_short_text'],
                'suggested_cta' => $idea['suggested_cta'],
                'suggested_photo_brief' => $idea['suggested_photo_brief'],
                'why_this_helps' => $idea['why_this_helps'],
                'what_to_verify' => $idea['what_to_verify'],
                'source_opportunity_ids' => $idea['source_opportunity_ids'],
                'source_domains' => $idea['source_domains'],
                'source_count' => $idea['source_count'],
                'needs_source_check' => $idea['needs_source_check'],
                'brand_voice_business_type' => $idea['brand_voice_business_type'],
                'brand_voice_tone' => $idea['brand_voice_tone'],
                'ai_provider' => 'rule_based_v3',
                'quality_flags' => $idea['quality_flags'],
                'generated_at' => now(),
                'metadata' => $idea['metadata'],
            ]);
        }
    }

    private function collectThemeCounts(array $filtered): array
    {
        $counts = [];
        foreach ($filtered as $themes) {
            foreach ($themes as $theme => $sources) {
                $counts[$theme] = ($counts[$theme] ?? 0) + $sources->count();
            }
        }

        return $counts;
    }

    private function countNotSuitable(array $grouped): int
    {
        $count = 0;
        foreach ($grouped as $themes) {
            if (isset($themes[self::THEME_NOT_SUITABLE])) {
                $count += $themes[self::THEME_NOT_SUITABLE]->count();
            }
        }

        return $count;
    }
}
