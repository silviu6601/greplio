<?php

namespace App\Filament\Admin\Pages;

use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\AiResearchRun;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\AiBrain\ProposalDraftService;
use App\Services\AiBrain\ResearchService;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\GrowthReport\KeywordDiscovery;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use LogicException;

class AiBrainModule extends Page
{
    protected string $view = 'filament.admin.pages.ai-brain-module';

    protected static ?string $slug = 'ai-brain/{feature}';

    public string $featureKey = '';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(string $feature): void
    {
        $this->featureKey = $feature;
        $this->feature();
    }

    public function getTitle(): string
    {
        return $this->feature()?->name ?: __('AI Intelligence Module');
    }

    public function getHeading(): ?string
    {
        return null;
    }

    public function runResearch(): void
    {
        $this->authorizeAdmin();

        try {
            $run = app(ResearchService::class)->request($this->feature(), 'manual', auth()->user());
            Notification::make()
                ->title(__('Research queued'))
                ->body(__('Run :uuid is waiting for the AI worker.', ['uuid' => $run->uuid]))
                ->success()
                ->send();
        } catch (AiBrainException|LogicException $exception) {
            $this->failureNotification($exception);
        }
    }

    public function toggleResearchPause(): void
    {
        $this->authorizeAdmin();
        $feature = $this->feature();

        $feature->forceFill([
            'research_status' => $feature->research_status === 'paused' ? 'idle' : 'paused',
            'research_enabled' => $feature->research_status === 'paused',
        ])->save();
        AiActivationEvent::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'actor_id' => auth()->id(),
            'action' => $feature->research_status === 'paused' ? 'pause' : 'resume',
        ]);

        Notification::make()->title(__('Research state updated'))->success()->send();
    }

    public function editScheduleAction(): Action
    {
        return Action::make('editSchedule')
            ->label(__('Edit research settings'))
            ->icon('heroicon-o-calendar-days')
            ->schema([
                Select::make('research_schedule')
                    ->label(__('Research schedule'))
                    ->options([
                        'daily' => __('Daily'),
                        'weekly' => __('Weekly'),
                        'monthly' => __('Monthly'),
                    ])
                    ->required(),
                Toggle::make('research_enabled')
                    ->label(__('Research enabled')),
                TextInput::make('research_cost_limit')
                    ->label(__('Module cost limit (USD)'))
                    ->numeric()
                    ->minValue(0),
            ])
            ->fillForm(fn (): array => [
                'research_schedule' => $this->feature()->research_schedule,
                'research_enabled' => $this->feature()->research_enabled,
                'research_cost_limit' => $this->feature()->research_cost_limit,
            ])
            ->modalSubmitActionLabel(__('Save research settings'))
            ->action(fn (array $data): mixed => $this->updateResearchSettings($data));
    }

    /**
     * @param  array{research_schedule: string, research_enabled: bool, research_cost_limit: mixed}  $data
     */
    public function updateResearchSettings(array $data): void
    {
        $this->authorizeAdmin();
        $feature = $this->feature();
        $feature->forceFill([
            'research_schedule' => $data['research_schedule'],
            'research_enabled' => (bool) $data['research_enabled'],
            'research_cost_limit' => $data['research_cost_limit'],
            'research_status' => $data['research_enabled'] ? 'idle' : 'paused',
            'next_research_at' => $data['research_enabled']
                ? $this->nextResearchAt($data['research_schedule'])
                : null,
        ])->save();
        AiActivationEvent::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'actor_id' => auth()->id(),
            'action' => 'settings_update',
            'notes' => json_encode($data, JSON_THROW_ON_ERROR),
        ]);
        Notification::make()->title(__('Research settings saved'))->success()->send();
    }

    public function evaluateProposal(int $proposalId): void
    {
        $this->authorizeAdmin();
        $proposal = $this->feature()->proposals()->findOrFail($proposalId);

        try {
            app(EvaluationService::class)->request($proposal, auth()->user());
            Notification::make()->title(__('Evaluation queued'))->success()->send();
        } catch (AiBrainException|LogicException $exception) {
            $this->failureNotification($exception);
        }
    }

    public function approveProposal(int $proposalId): void
    {
        $this->runLifecycle($proposalId, fn (IntelligenceLifecycleService $service, AiImprovementProposal $proposal): mixed => $service->approve($proposal, auth()->user()), __('Proposal approved'));
    }

    public function rejectProposal(int $proposalId): void
    {
        $this->runLifecycle($proposalId, fn (IntelligenceLifecycleService $service, AiImprovementProposal $proposal): mixed => $service->reject($proposal, auth()->user()), __('Proposal rejected'));
    }

    public function activateProposal(int $proposalId): void
    {
        $this->runLifecycle($proposalId, fn (IntelligenceLifecycleService $service, AiImprovementProposal $proposal): mixed => $service->activate($proposal, auth()->user()), __('Version activated'));
    }

    public function rollbackProposal(int $proposalId): void
    {
        $this->runLifecycle($proposalId, fn (IntelligenceLifecycleService $service, AiImprovementProposal $proposal): mixed => $service->rollback($proposal, auth()->user()), __('Version rolled back'));
    }

    public function activateProposalAction(): Action
    {
        return Action::make('activateProposal')
            ->requiresConfirmation()
            ->modalHeading(__('Activate this approved intelligence version?'))
            ->modalDescription(__('The current active knowledge and prompt versions will be superseded. This action is audited and reversible.'))
            ->modalSubmitActionLabel(__('Activate version'))
            ->action(fn (array $arguments): mixed => $this->activateProposal((int) $arguments['proposalId']));
    }

    public function rollbackProposalAction(): Action
    {
        return Action::make('rollbackProposal')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Roll back this intelligence version?'))
            ->modalDescription(__('Restore the previously active knowledge and prompt versions. This action is audited.'))
            ->modalSubmitActionLabel(__('Roll back'))
            ->action(fn (array $arguments): mixed => $this->rollbackProposal((int) $arguments['proposalId']));
    }

    /**
     * The prompt, model and version each operation of this module runs right now.
     *
     * @return array<int, array{key: string, prompt: AiBrainPrompt, provider: string, model: string, state: string, changeable: bool}>
     */
    public function inUse(): array
    {
        $weekly = [ContextualAdvisor::PROMPT, KeywordDiscovery::KEY];

        return $this->feature()->prompts()->orderBy('key')->orderByDesc('version')->get()->groupBy('key')
            ->map(function (Collection $versions, string $key) use ($weekly): ?array {
                $active = $versions->first(fn (AiBrainPrompt $p): bool => $p->status === 'active' && $p->is_active);
                // Only a development deployment runs an unapproved draft of the weekly prompts.
                $prompt = $active ?? (in_array($key, $weekly, true) ? $versions->firstWhere('status', 'draft') : null);
                if ($prompt === null) {
                    return null;
                }
                $route = (string) data_get($prompt->model_settings, 'route', 'generation');

                return ['key' => $key, 'prompt' => $prompt,
                    'provider' => (string) (data_get($prompt->model_settings, 'provider') ?? config("services.ai_brain.{$route}_provider", 'deepseek')),
                    'model' => (string) (data_get($prompt->model_settings, 'model') ?? config("services.ai_brain.{$route}_model")),
                    'state' => $active !== null ? __('Approved and active') : __('Draft: runs on development only; production shows nothing from it'),
                    'changeable' => in_array($key, $weekly, true) && $active !== null, 'editable' => in_array($key, $weekly, true)];
            })->filter()->values()->all();
    }

    /** @return array<string, string> module name => knowledge the weekly advice reads from it */
    public function adviceKnowledge(): array
    {
        if ($this->featureKey !== ContextualAdvisor::FEATURE) {
            return [];
        }

        return AiBrainFeature::query()->whereIn('key', config('continuous_intelligence.knowledge_modules'))->orderBy('name')->get()
            ->mapWithKeys(fn (AiBrainFeature $f): array => [$f->name => ($v = $f->activeKnowledgeVersion()) ? 'v'.$v->version : __('none approved')])
            ->all();
    }

    public function changeModelAction(): Action
    {
        return Action::make('changeModel')
            ->label(__('Propose another model'))
            ->schema([Select::make('model')->label(__('Provider and model'))->options($this->models())->required()])
            ->modalDescription(__('This creates a proposal. Evaluate, approve and activate it below; nothing changes until then.'))
            ->modalSubmitActionLabel(__('Create proposal'))
            ->action(fn (array $data, array $arguments): mixed => $this->proposeModel((int) $arguments['promptId'], $data['model']));
    }

    public function proposeModel(int $promptId, string $choice): void
    {
        $this->authorizeAdmin();
        abort_unless(array_key_exists($choice, $this->models()), 422);
        $feature = $this->feature();
        $current = $feature->prompts()->whereIn('key', [ContextualAdvisor::PROMPT, KeywordDiscovery::KEY])->where('status', 'active')->findOrFail($promptId);
        $knowledge = $feature->activeKnowledgeVersion() ?? abort(422);
        [$provider, $model] = explode('/', $choice, 2);
        $draft = app(PromptRegistryService::class)->createDraft($feature, $current->key, [
            ...$current->only(['title', 'purpose', 'system_template', 'user_template', 'variables', 'output_schema']),
            'model_settings' => [...(array) $current->model_settings, 'provider' => $provider, 'model' => $model],
        ]);
        app(ProposalDraftService::class)->draft($feature, [...(array) $knowledge->content, 'copy_of' => $knowledge->getKey()], $draft, "Run {$current->key} on {$choice}; knowledge unchanged.", auth()->user());
        Notification::make()->title(__('Proposal created'))->success()->send();
    }

    public function editWordingAction(): Action
    {
        return Action::make('editWording')
            ->label(__('Edit wording'))
            ->fillForm(fn (array $arguments): array => ['wording' => (string) $this->feature()->prompts()->findOrFail((int) $arguments['promptId'])->system_template])
            ->schema([Textarea::make('wording')->label(__('Instructions to the model'))->required()->maxLength(6000)->rows(12)])
            ->modalDescription(__('This saves a new draft as a proposal. Evaluate, approve and activate it below; the version in use stays as it is.'))
            ->modalSubmitActionLabel(__('Save draft'))
            ->action(fn (array $data, array $arguments): mixed => $this->proposeWording((int) $arguments['promptId'], $data['wording']));
    }

    public function proposeWording(int $promptId, string $wording): void
    {
        $this->authorizeAdmin();
        abort_unless(filled($wording) && mb_strlen($wording) <= 6000, 422);
        $feature = $this->feature();
        $current = $feature->prompts()->whereIn('key', [ContextualAdvisor::PROMPT, KeywordDiscovery::KEY])->whereIn('status', ['active', 'draft'])->findOrFail($promptId);
        $active = $feature->activeKnowledgeVersion();
        $knowledge = $active ?? $feature->proposals()->where('ai_brain_prompt_id', $promptId)->latest('id')->first()?->knowledgeVersion ?? abort(422);
        $draft = app(PromptRegistryService::class)->createDraft($feature, $current->key, [
            ...$current->only(['title', 'purpose', 'user_template', 'variables', 'output_schema', 'model_settings']),
            'system_template' => trim($wording),
        ]);
        app(ProposalDraftService::class)->draft($feature, [...(array) $knowledge->content, ...($active ? ['copy_of' => $active->getKey()] : [])], $draft, "Edited wording of {$current->key}; knowledge unchanged.", auth()->user());
        Notification::make()->title(__('Draft saved as a proposal'))->success()->send();
    }

    /** @return array<string, string> */
    private function models(): array
    {
        return collect((array) config('services.ai_brain.providers'))
            ->filter(fn (array $provider): bool => filled($provider['api_key'] ?? null))
            ->flatMap(fn (array $provider, string $key): array => collect(array_keys((array) ($provider['model_pricing'] ?? [])))
                ->mapWithKeys(fn (string $model): array => ["{$key}/{$model}" => "{$key} / {$model}"])->all())
            ->all();
    }

    public function feature(): AiBrainFeature
    {
        return AiBrainFeature::query()
            ->where('key', $this->featureKey)
            ->firstOrFail();
    }

    /**
     * @return Collection<int, AiResearchRun>
     */
    public function researchRuns(): Collection
    {
        return $this->feature()->researchRuns()->with('sources')->latest()->limit(15)->get();
    }

    /**
     * @return Collection<int, AiKnowledgeVersion>
     */
    public function knowledgeVersions(): Collection
    {
        return $this->feature()->knowledgeVersions()->latest('version')->get();
    }

    /**
     * @return Collection<int, AiBrainPrompt>
     */
    public function prompts(): Collection
    {
        return $this->feature()->prompts()->orderBy('key')->orderByDesc('version')->get();
    }

    /**
     * @return Collection<int, AiImprovementProposal>
     */
    public function proposals(): Collection
    {
        return $this->feature()->proposals()
            ->with(['knowledgeVersion', 'prompt', 'evaluations'])
            ->latest()
            ->limit(15)
            ->get();
    }

    /**
     * @return Collection<int, AiEvaluation>
     */
    public function evaluations(): Collection
    {
        return AiEvaluation::query()
            ->where('ai_brain_feature_id', $this->feature()->getKey())
            ->latest()
            ->limit(15)
            ->get();
    }

    /**
     * @return Collection<int, AiExecution>
     */
    public function executions(): Collection
    {
        return AiExecution::query()
            ->where('ai_brain_feature_id', $this->feature()->getKey())
            ->with(['prompt', 'knowledgeVersion'])
            ->latest('created_at')
            ->limit(20)
            ->get();
    }

    /**
     * @return Collection<int, AiActivationEvent>
     */
    public function activationEvents(): Collection
    {
        return AiActivationEvent::query()
            ->where('ai_brain_feature_id', $this->feature()->getKey())
            ->latest('created_at')
            ->limit(20)
            ->get();
    }

    /**
     * @return array<int, array{prompt: AiBrainPrompt, preview: string}>
     */
    public function promptPreviews(): array
    {
        return $this->feature()->prompts()
            ->where('status', 'active')
            ->orderBy('key')
            ->get()
            ->map(function (AiBrainPrompt $prompt): array {
                $variables = collect((array) $prompt->variables)
                    ->mapWithKeys(fn (string $variable): array => [$variable => $this->syntheticValue($variable)])
                    ->all();

                return [
                    'prompt' => $prompt,
                    'preview' => app(PromptRegistryService::class)->compose($prompt, $variables),
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array{key: string, versions: Collection<int, AiBrainPrompt>}>
     */
    public function promptComparisons(): array
    {
        return $this->feature()->prompts()
            ->orderBy('key')
            ->orderByDesc('version')
            ->get()
            ->groupBy('key')
            ->filter(fn (Collection $versions): bool => $versions->count() > 1)
            ->map(fn (Collection $versions, string $key): array => [
                'key' => $key,
                'versions' => $versions->take(2)->values(),
            ])
            ->values()
            ->all();
    }

    public function totalCost(): float
    {
        return (float) AiExecution::query()
            ->where('ai_brain_feature_id', $this->feature()->getKey())
            ->sum('estimated_cost');
    }

    private function runLifecycle(int $proposalId, callable $callback, string $message): void
    {
        $this->authorizeAdmin();
        $proposal = $this->feature()->proposals()->findOrFail($proposalId);

        try {
            $callback(app(IntelligenceLifecycleService::class), $proposal);
            Notification::make()->title($message)->success()->send();
        } catch (LogicException|AiBrainException $exception) {
            $this->failureNotification($exception);
        }
    }

    private function failureNotification(\Throwable $exception): void
    {
        Notification::make()
            ->title(__('Action could not be completed'))
            ->body($exception->getMessage())
            ->danger()
            ->send();
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    private function syntheticValue(string $variable): string
    {
        return match ($variable) {
            'feature' => $this->feature()->name,
            'objectives' => implode("\n- ", (array) $this->feature()->research_objectives),
            'approved_sources' => implode("\n", array_column((array) $this->feature()->approved_sources, 'url')),
            'current_knowledge', 'knowledge' => '[synthetic approved knowledge]',
            'findings' => '[synthetic approved findings]',
            'business_name' => 'Example Local Business',
            'review' => 'The team was helpful and explained the next steps clearly.',
            'rating' => '5',
            'language' => 'English',
            'fixtures' => '[synthetic review fixtures]',
            default => '[synthetic value]',
        };
    }

    private function nextResearchAt(string $schedule): Carbon
    {
        return match ($schedule) {
            'daily' => now()->addDay(),
            'monthly' => now()->addMonth(),
            default => now()->addWeek(),
        };
    }
}
