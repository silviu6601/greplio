<?php

namespace App\Filament\Admin\Pages;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use Filament\Pages\Page;

class AiBrain extends Page
{
    protected string $view = 'filament.admin.pages.ai-brain';

    protected static ?string $slug = 'ai-brain';

    protected static ?string $navigationLabel = 'AI Brain';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Central registry for every application-owned intelligence module and prompt. Production AI features are introduced only after their module is registered here.');
    }

    /**
     * @return array<int, AiBrainFeature>
     */
    public function features(): array
    {
        return AiBrainFeature::query()
            ->withCount('prompts')
            ->orderBy('sort')
            ->get()
            ->all();
    }

    public function promptCount(): int
    {
        return AiBrainPrompt::query()->count();
    }

    public function activePromptCount(): int
    {
        return AiBrainPrompt::query()->where('is_active', true)->count();
    }
}
