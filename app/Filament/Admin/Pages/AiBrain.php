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
        return __('Shared evidence, versioned knowledge, transparent prompts, evaluations and audited activation for every Greplio intelligence module.');
    }

    /**
     * @return array<int, AiBrainFeature>
     */
    public function features(): array
    {
        return AiBrainFeature::query()
            ->withCount(['prompts', 'researchRuns', 'knowledgeVersions', 'proposals'])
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

    public function totalResearchCost(): float
    {
        return (float) AiBrainFeature::query()->sum('research_cost_total');
    }

    /**
     * @return array<string, mixed>
     */
    public function modelConfiguration(): array
    {
        $generationModel = (string) config('services.ai_brain.generation_model', 'deepseek-flash');

        return [
            'generation_provider' => (string) config('services.ai_brain.generation_provider', 'deepseek'),
            'generation_model' => $generationModel,
            'research_provider' => (string) config('services.ai_brain.research_provider', 'openai'),
            'research_model' => (string) config('services.ai_brain.research_model', ''),
            'evaluation_provider' => (string) config('services.ai_brain.evaluation_provider', 'deepseek'),
            'evaluation_model' => (string) config('services.ai_brain.evaluation_model', 'deepseek-flash'),
            'deepseek_thinking_default' => (bool) config('services.ai_brain.providers.deepseek.thinking_default_enabled', true),
            'deepseek_pricing_version' => (string) config("services.ai_brain.providers.deepseek.model_pricing.{$generationModel}.pricing_version", ''),
            'keyword_cache_enabled' => (bool) config('services.prospect_intelligence.keyword_cache_enabled', true),
            'keyword_cache_ttl_seconds' => (int) config('services.prospect_intelligence.keyword_cache_ttl_seconds', 86400),
        ];
    }
}
