<?php

namespace App\Services\Greplio\LocationSeoEvents;

use App\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SeasonalOpportunityCalendarService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function opportunities(Location $location, int $lookaheadDays = 45): array
    {
        $today = CarbonImmutable::today();
        $until = $today->addDays($lookaheadDays);

        $opportunities = collect($this->baseCalendar($location))
            ->filter(fn (array $event): bool => $event['date']->betweenIncluded($today, $until))
            ->map(fn (array $event): array => [
                'source_type' => 'seasonal_calendar',
                'title' => $event['title'],
                'summary' => $event['summary'],
                'event_date' => $event['date']->toDateString(),
                'start_date' => $event['date']->toDateString(),
                'end_date' => null,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
                'source_url' => null,
                'source_domain' => null,
                'category_match' => $event['category_match'],
                'relevance_score' => $event['relevance_score'],
                'confidence_score' => 90,
                'discovered_at' => now(),
                'metadata' => [
                    'safe_note' => 'Seasonal opportunity only. Do not imply a real event, discount, or partnership unless approved.',
                ],
            ])
            ->values();

        if ($opportunities->isEmpty()) {
            $opportunities = $this->fallbackOpportunities($location, $today);
        }

        return $opportunities
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function baseCalendar(Location $location): array
    {
        $year = (int) now()->year;
        $latestSnapshot = $location->locationSeoSnapshots()->latest('synced_at')->first();
        $category = Str::of((string) data_get($latestSnapshot?->categories, 0, ''))->lower();

        $events = [
            ['New Year planning', 'January 1', 'Share practical ways customers can start the year with your business.'],
            ['Valentine\'s Day', 'February 14', 'Create a timely local post without inventing offers or urgency.'],
            ['International Women\'s Day', 'March 8', 'Highlight team/community appreciation with factual wording.'],
            ['Summer season', 'June 1', 'Promote seasonal services, hours, or helpful preparation tips.'],
            ['Back to school', 'August 15', 'Share useful local planning content if relevant to customers.'],
            ['Halloween', 'October 31', 'Suggest safe seasonal photos, local tips, or family-friendly content.'],
            ['Black Friday / Cyber Monday', 'November 27', 'Only mention offers that are actually planned and approved.'],
            ['Christmas / holiday season', 'December 15', 'Share holiday hours, gift ideas, menus, or service availability.'],
        ];

        if ($category->contains(['restaurant', 'cafe', 'coffee', 'bar'])) {
            $events[] = ['International Coffee Day', 'October 1', 'Post about real drinks, menu items, or behind-the-scenes photos.'];
            $events[] = ['World Food Day', 'October 16', 'Share food-focused content with accurate menu claims only.'];
        }

        if ($category->contains(['salon', 'spa', 'wellness'])) {
            $events[] = ['Self-care season', 'September 1', 'Share wellness tips and real appointment/service availability.'];
        }

        if ($category->contains(['gym', 'fitness'])) {
            $events[] = ['Fitness planning season', 'January 7', 'Share conservative habit-building tips and real programs.'];
        }

        if ($category->contains(['dentist', 'clinic', 'health'])) {
            $events[] = ['Oral health awareness', 'March 20', 'Share educational reminders only; avoid treatment guarantees.'];
        }

        return collect($events)
            ->flatMap(function (array $event) use ($year): array {
                $date = CarbonImmutable::parse($event[1].' '.$year);

                return [[
                    'title' => $event[0],
                    'date' => $date,
                    'summary' => $event[2],
                    'category_match' => ['seasonal'],
                    'relevance_score' => 65,
                ], [
                    'title' => $event[0],
                    'date' => $date->addYear(),
                    'summary' => $event[2],
                    'category_match' => ['seasonal'],
                    'relevance_score' => 65,
                ]];
            })
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function fallbackOpportunities(Location $location, CarbonImmutable $today)
    {
        $latestSnapshot = $location->locationSeoSnapshots()->latest('synced_at')->first();
        $category = (string) data_get($latestSnapshot?->categories, 0, 'local business');
        $month = $today->format('F');
        $area = $location->city ?: 'the local area';

        return collect([[
            'title' => "{$month} local update idea",
            'summary' => "Share a practical {$month} update for customers near {$area} without inventing an event, offer, or urgency.",
            'date' => $today->addDays(7),
            'category_match' => ['monthly', $category],
            'relevance_score' => 55,
        ], [
            'title' => 'Local weekend planning content',
            'summary' => 'Create a helpful weekend planning post tied to real hours, availability, services, or visit tips.',
            'date' => $today->addDays(3),
            'category_match' => ['local_weekend', $category],
            'relevance_score' => 55,
        ], [
            'title' => 'Upcoming seasonal content prompt',
            'summary' => 'Plan a safe seasonal post that connects customer needs to real business services or photos only.',
            'date' => $today->addDays(14),
            'category_match' => ['seasonal', $category],
            'relevance_score' => 50,
        ]])
            ->map(fn (array $event): array => [
                'source_type' => 'seasonal_calendar',
                'title' => $event['title'],
                'summary' => $event['summary'],
                'event_date' => $event['date']->toDateString(),
                'start_date' => $event['date']->toDateString(),
                'end_date' => null,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
                'source_url' => null,
                'source_domain' => null,
                'category_match' => $event['category_match'],
                'relevance_score' => $event['relevance_score'],
                'confidence_score' => 85,
                'discovered_at' => now(),
                'metadata' => [
                    'safe_note' => 'Evergreen seasonal content prompt only. Do not imply a real event, discount, or partnership unless approved.',
                ],
            ])
            ->values();
    }
}
