<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\LocationSeoEventPostIdea;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\On;
use UnitEnum;

class LocalEventPostIdeasPage extends Page
{
    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Local Event Post Ideas';

    protected static ?string $title = 'Local Event Post Ideas';

    protected static UnitEnum|string|null $navigationGroup = 'Growth Assets';

    protected string $view = 'filament.dashboard.location-seo-event-post-ideas.cards';

    public function getSubheading(): ?string
    {
        return __('Review Brand Voice-aware Google post drafts inspired by local events. Greplio never publishes automatically.');
    }

    public function getViewData(): array
    {
        $tenantId = filament()->getTenant()?->id;

        if ($tenantId === null) {
            return [
                'ideas' => collect(),
                'total' => 0,
                'needsCheckCount' => 0,
                'readyCount' => 0,
                'hiddenCount' => 0,
            ];
        }

        $ideas = LocationSeoEventPostIdea::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('dismissed_at')
            ->whereNotIn('theme', ['not_suitable'])
            ->with('location')
            ->orderByDesc('generated_at')
            ->limit(12)
            ->get();

        return [
            'ideas' => $ideas,
            'total' => LocationSeoEventPostIdea::where('tenant_id', $tenantId)->count(),
            'needsCheckCount' => LocationSeoEventPostIdea::where('tenant_id', $tenantId)->whereNull('dismissed_at')->where('needs_source_check', true)->count(),
            'readyCount' => LocationSeoEventPostIdea::where('tenant_id', $tenantId)->whereNull('dismissed_at')->whereNotNull('suggested_post_text')->count(),
            'hiddenCount' => LocationSeoEventPostIdea::where('tenant_id', $tenantId)->whereNotNull('dismissed_at')->count(),
        ];
    }

    #[On('dismissIdea')]
    public function dismissIdea(int $id): void
    {
        $idea = LocationSeoEventPostIdea::findOrFail($id);
        if ($idea->tenant_id === filament()->getTenant()?->id) {
            $idea->update(['dismissed_at' => now()]);
        }
    }
}
