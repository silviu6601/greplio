<?php

namespace App\Filament\Admin\Pages;

use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderInventory;
use App\Services\AiBrain\AiTaskConfigurationService;
use App\Services\AiBrain\AiTaskRegistry;
use App\Services\AiBrain\PromptRegistryService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use LogicException;

/** One task: what it runs, the exact request, its versions and its executions. */
class AiTask extends Page
{
    protected string $view = 'filament.admin.pages.ai-task';

    protected static ?string $slug = 'ai-tasks/{module}/{task}';

    public string $module = '';

    public string $task = '';

    /** Another version whose request is previewed; null previews the one in use. */
    public ?int $previewId = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(string $module, string $task): void
    {
        $this->module = $module;
        $this->task = $task;
        abort_if($this->shown() === null, 404);
    }

    public function getTitle(): string
    {
        return $this->definition()['name'];
    }

    public function getSubheading(): ?string
    {
        return $this->definition()['purpose'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('configure')
                ->label(__('Change model or wording'))
                ->visible(fn (): bool => $this->definition()['status'] !== AiTaskRegistry::NOT_CALLED)
                ->modalDescription(__('This saves a new draft. The version in use stays until you test, approve and activate the draft.'))
                ->fillForm(function (): array {
                    $prompt = $this->shown();
                    $preview = app(AiTaskConfigurationService::class)->preview($prompt);

                    return ['choice' => $preview['provider'].'/'.$preview['model'], 'system_template' => $prompt->system_template, 'user_template' => $prompt->user_template,
                        'reasoning_effort' => data_get($prompt->model_settings, 'reasoning_effort'), 'max_output_tokens' => data_get($prompt->model_settings, 'max_output_tokens')];
                })
                ->schema([
                    Select::make('choice')->label(__('Provider and model'))->options(fn (): array => app(AiProviderInventory::class)->choices($this->definition()['needs']))->required(),
                    Textarea::make('system_template')->label(__('Instructions'))->rows(10)->required()->maxLength(12000),
                    Textarea::make('user_template')->label(__('Input template'))->rows(6)->required()->maxLength(6000),
                    Select::make('reasoning_effort')->label(__('Reasoning effort'))->options(['low' => __('Low'), 'medium' => __('Medium'), 'high' => __('High')])->placeholder(__('Task default')),
                    TextInput::make('max_output_tokens')->label(__('Output limit (tokens)'))->numeric()->placeholder(__('Task default')),
                ])
                ->modalSubmitActionLabel(__('Save draft'))
                ->action(fn (array $data) => $this->run(fn (AiTaskConfigurationService $service) => $service->draft($this->shown(), $data, auth()->user()), __('Draft saved'))),
        ];
    }

    public function testVersionAction(): Action
    {
        return Action::make('testVersion')->requiresConfirmation()
            ->modalHeading(__('Run a paid test?'))
            ->modalDescription(__('The draft and the version in use answer the same invented case, then a judge checks the draft. This usually costs a few cents.'))
            ->modalSubmitActionLabel(__('Run test'))
            ->action(function (array $arguments): void {
                set_time_limit(300);
                $this->run(fn (AiTaskConfigurationService $service) => $service->test($this->version((int) $arguments['promptId']), auth()->user()), __('Test finished'));
            });
    }

    public function approve(int $promptId): void
    {
        $this->run(fn (AiTaskConfigurationService $service) => $service->approve($this->version($promptId), auth()->user()), __('Version approved'));
    }

    public function activateVersionAction(): Action
    {
        return Action::make('activateVersion')->requiresConfirmation()
            ->modalHeading(__('Use this version from now on?'))
            ->modalDescription(__('Only this task changes. You can roll back.'))
            ->action(fn (array $arguments) => $this->run(fn (AiTaskConfigurationService $service) => $service->activate($this->version((int) $arguments['promptId']), auth()->user()), __('Version activated')));
    }

    public function rollbackVersionAction(): Action
    {
        return Action::make('rollbackVersion')->color('danger')->requiresConfirmation()
            ->modalHeading(__('Restore the previous version of this task?'))
            ->action(fn (array $arguments) => $this->run(fn (AiTaskConfigurationService $service) => $service->rollback($this->version((int) $arguments['promptId']), auth()->user()), __('Previous version restored')));
    }

    public function feature(): AiBrainFeature
    {
        return AiBrainFeature::query()->where('key', $this->module)->firstOrFail();
    }

    /** The version in use, or the newest one when none is active. */
    public function shown(): ?AiBrainPrompt
    {
        return app(PromptRegistryService::class)->activeFor($this->feature(), $this->task)
            ?? $this->feature()->prompts()->where('key', $this->task)->latest('version')->first();
    }

    public function previewed(): AiBrainPrompt
    {
        return $this->previewId === null ? $this->shown() : $this->version($this->previewId);
    }

    public function definition(): array
    {
        return app(AiTaskRegistry::class)->describe($this->shown());
    }

    public function preview(): array
    {
        return app(AiTaskConfigurationService::class)->preview($this->previewed());
    }

    public function versions(): Collection
    {
        return $this->feature()->prompts()->where('key', $this->task)->orderByDesc('version')->limit(12)->get();
    }

    public function testOf(AiBrainPrompt $prompt): ?AiEvaluation
    {
        return app(AiTaskConfigurationService::class)->latestTest($prompt);
    }

    public function canRollBack(AiBrainPrompt $prompt): bool
    {
        return $prompt->status === 'active' && $prompt->getKey() === $this->shown()->getKey()
            && AiActivationEvent::query()->where('action', 'task_activate')->where('ai_brain_prompt_id', $prompt->getKey())->whereNotNull('previous_prompt_version_id')->exists();
    }

    public function executions(): Collection
    {
        return AiExecution::query()->whereIn('ai_brain_prompt_id', $this->feature()->prompts()->where('key', $this->task)->pluck('id'))->with('prompt')->latest('id')->limit(15)->get();
    }

    private function version(int $id): AiBrainPrompt
    {
        return $this->feature()->prompts()->where('key', $this->task)->findOrFail($id);
    }

    private function run(callable $callback, string $message): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        try {
            $callback(app(AiTaskConfigurationService::class));
            Notification::make()->title($message)->success()->send();
        } catch (LogicException|AiBrainException $exception) {
            Notification::make()->title(__('Not done'))->body($exception->getMessage())->danger()->send();
        }
    }
}
