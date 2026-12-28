<?php

namespace App\Filament\Dashboard\Pages\Location;

use Livewire\Attributes\Url;

class MapRankings extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/rankings';

    protected string $view = 'filament.dashboard.location.rankings';

    #[Url]
    public string $keyword = '';

    public function getTitle(): string
    {
        return __('Google Maps Rankings');
    }

    public function getSubheading(): ?string
    {
        return __('Where you appear on Google Maps when customers near you search.');
    }

    /** @return array<int, string> */
    public function keywords(): array
    {
        return array_keys((array) ($this->observation()['ranking'] ?? []));
    }

    /** @return ?array<string, mixed> */
    public function scan(): ?array
    {
        $keywords = $this->keywords();
        $keyword = in_array($this->keyword, $keywords, true) ? $this->keyword : ($keywords[0] ?? null);

        return $keyword === null ? null : ['keyword' => $keyword, ...$this->observation()['ranking'][$keyword]];
    }

    /**
     * Earlier readings of the same search taken with the same settings, so they compare.
     *
     * @return array<int, array{at: string, top3: int, points: int}>
     */
    public function history(): array
    {
        $scan = $this->scan();
        if ($scan === null) {
            return [];
        }
        $fingerprint = $scan['configuration']['fingerprint'] ?? null;

        return $this->location()->weeklyManagerCycles()->whereNotNull('summary->intelligence')->latest('updated_at')->limit(30)->get()
            ->map(fn ($cycle): ?array => $cycle->summary['intelligence']['observation']['ranking'][$scan['keyword']] ?? null)
            ->filter(fn (?array $held): bool => $held !== null && ($held['configuration']['fingerprint'] ?? null) === $fingerprint && isset($held['observed_at']))
            ->unique('observed_at')
            ->map(function (array $held): array {
                $usable = collect($held['points'])->where('status', '!=', 'provider_failure');

                return ['at' => $held['observed_at'], 'points' => $usable->count(),
                    'top3' => $usable->filter(fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3)->count()];
            })
            ->sortByDesc('at')->values()->all();
    }
}
