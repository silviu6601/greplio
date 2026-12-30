<?php

namespace App\Filament\Admin\Pages;

use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderInventory;
use App\Services\AiBrain\AiProviderPolicy;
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

                    return ['choice' => $preview['provider'].'/'.$preview['model'], 'thinking' => data_get($prompt->model_settings, 'thinking'), 'system_template' => $prompt->system_template, 'user_template' => $prompt->user_template,
                        'reasoning_effort' => data_get($prompt->model_settings, 'reasoning_effort'), 'max_output_tokens' => data_get($prompt->model_settings, 'max_output_tokens')];
                })
                ->schema([
                    Select::make('choice')->label(__('Provider and model'))->options(fn (): array => app(AiProviderInventory::class)->choices($this->definition()['needs']))->required()
                        ->helperText(__('Anything other than :standard needs the owner’s approval before it can be tested or used.', ['standard' => AiProviderPolicy::PROVIDER.'/'.AiProviderPolicy::MODEL])),
                    Textarea::make('system_template')->label(__('Instructions'))->rows(10)->required()->maxLength(12000),
                    Textarea::make('user_template')->label(__('Input template'))->rows(6)->required()->maxLength(6000),
                    Select::make('thinking')->label(__('Thinking mode'))->options(['disabled' => __('Off'), 'enabled' => __('On')])->placeholder(__('Task default')),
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

    public function approveRouteAction(): Action
    {
        return Action::make('approveRoute')->requiresConfirmation()
            ->modalHeading(__('Allow another provider or model for this draft?'))
            ->modalDescription(__('This allows only this draft’s exact content, provider and model to be tested. It does not activate anything.'))
            ->schema([$this->reasonField()])
            ->action(fn (array $arguments, array $data) => $this->run(fn (AiTaskConfigurationService $service) => $service->approveRoute($this->version((int) $arguments['promptId']), auth()->user(), $data['reason']), __('Alternative route approved for this draft')));
    }

    public function approveVersionAction(): Action
    {
        return Action::make('approveVersion')->requiresConfirmation()
            ->modalHeading(__('Approve this version?'))
            ->schema([$this->reasonField()])
            ->action(fn (array $arguments, array $data) => $this->run(fn (AiTaskConfigurationService $service) => $service->approve($this->version((int) $arguments['promptId']), auth()->user(), $data['reason']), __('Version approved')));
    }

    public function activateVersionAction(): Action
    {
        return Action::make('activateVersion')->requiresConfirmation()
            ->modalHeading(__('Use this version from now on?'))
            ->modalDescription(__('Only this task changes. You can roll back.'))
            ->schema([$this->reasonField()])
            ->action(fn (array $arguments, array $data) => $this->run(fn (AiTaskConfigurationService $service) => $service->activate($this->version((int) $arguments['promptId']), auth()->user(), $data['reason']), __('Version activated')));
    }

    public function rollbackVersionAction(): Action
    {
        return Action::make('rollbackVersion')->color('danger')->requiresConfirmation()
            ->modalHeading(__('Restore the previous version of this task?'))
            ->schema([$this->reasonField()])
            ->action(fn (array $arguments, array $data) => $this->run(fn (AiTaskConfigurationService $service) => $service->rollback($this->version((int) $arguments['promptId']), auth()->user(), $data['reason']), __('Previous version restored')));
    }

    public function isOwner(): bool
    {
        return app(AiProviderPolicy::class)->isOwner(auth()->user());
    }

    /** Where the version in use got its authority. */
    public function approvalStatus(AiBrainPrompt $prompt): string
    {
        if ($prompt->approved_at && app(AiProviderPolicy::class)->isOwner($prompt->approver)) {
            return __('Approved by the owner on :date', ['date' => $prompt->approved_at->toDateString()]);
        }
        if (AiActivationEvent::query()->where('ai_brain_prompt_id', $prompt->getKey())->where('action', 'routing_migration')->exists()) {
            return __('Wording kept; moved to the standard model by owner decision :policy', ['policy' => AiProviderPolicy::VERSION]);
        }

        return $prompt->status === 'active' ? __('Shipped before the owner lock; wording retained') : __('Not approved');
    }

    /** @return array<string, mixed> the newest success, failure and the totals of this task */
    public function operationRecord(): array
    {
        $runs = AiExecution::query()->whereIn('ai_brain_prompt_id', $this->feature()->prompts()->where('key', $this->task)->pluck('id'));
        $success = (clone $runs)->where('status', 'success')->latest('id')->first();
        $failure = (clone $runs)->where('status', '!=', 'success')->latest('id')->first();

        return [
            'success' => $success, 'failure' => $failure,
            'input_tokens' => (int) (clone $runs)->sum('input_tokens'), 'output_tokens' => (int) (clone $runs)->sum('output_tokens'),
            'cost' => (float) (clone $runs)->sum('estimated_cost'),
        ];
    }

    private function reasonField(): Textarea
    {
        return Textarea::make('reason')->label(__('Reason'))->required()->minLength(5)->maxLength(1000)->rows(3);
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
