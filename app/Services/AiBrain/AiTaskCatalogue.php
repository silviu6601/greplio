<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use App\Models\AiExecution;

/** One row per task of every module, read from the same resolver the running code uses. */
class AiTaskCatalogue
{
    public function __construct(private readonly AiTaskRegistry $tasks, private readonly AiTaskResolver $resolver) {}

    /** Registered so it is visible; no code calls it and the policy would refuse it. */
    private function plannedImage(): array
    {
        return [
            'module' => null, 'module_name' => __('Google posts'), 'task' => 'gbp_post_image', 'name' => __('Google post image (planned)'),
            'status' => AiTaskRegistry::PLANNED, 'status_label' => __('Planned, inactive'), 'trigger' => __('Not built'),
            'configured' => __('OpenAI is reserved for this only; the DeepSeek standard writes its prompts'), 'effective' => 'openai / gpt-image-2.6-flare · '.__('inactive'),
            'version' => __('No active version'), 'knowledge' => '—', 'runs' => 0, 'cost' => '—', 'last_success' => null, 'failure' => null,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public function rows(): array
    {
        $runs = AiExecution::query()->whereNotNull('ai_brain_prompt_id')
            ->join('ai_brain_prompts', 'ai_brain_prompts.id', '=', 'ai_executions.ai_brain_prompt_id')
            ->groupBy('ai_brain_prompts.ai_brain_feature_id', 'ai_brain_prompts.key')
            ->selectRaw("ai_brain_prompts.ai_brain_feature_id as feature_id, ai_brain_prompts.key as task, count(*) as runs, sum(ai_executions.estimated_cost) as cost,
                max(case when ai_executions.status = 'success' then ai_executions.created_at end) as last_success,
                max(case when ai_executions.status <> 'success' then ai_executions.id end) as failure_id")
            ->get()->keyBy(fn ($row): string => $row->feature_id.':'.$row->task);
        $failures = AiExecution::query()->whereKey($runs->pluck('failure_id')->filter())->get()->keyBy('id');

        return AiBrainPrompt::query()->with('feature.knowledgeVersions')->orderByDesc('version')->get()
            ->groupBy(fn (AiBrainPrompt $prompt): string => $prompt->ai_brain_feature_id.':'.$prompt->key)
            ->mapWithKeys(function ($versions, string $id) use ($runs, $failures): array {
                $active = $versions->first(fn (AiBrainPrompt $p): bool => $p->status === 'active' && $p->is_active);
                $prompt = $active ?? $versions->first();
                $definition = $this->tasks->describe($prompt);
                $task = $this->resolver->route($prompt->key, $prompt);
                $run = $runs->get($id);
                $failure = $run?->failure_id ? $failures->get($run->failure_id) : null;
                $knowledge = $prompt->feature->knowledgeVersions->firstWhere('status', 'active');

                return ["{$prompt->feature->key}.{$prompt->key}" => [
                    'module' => $prompt->feature->key, 'module_name' => $prompt->feature->name, 'task' => $prompt->key,
                    'name' => $definition['name'], 'status' => $definition['status'], 'trigger' => $definition['trigger'],
                    // Without an approved version a live task runs its draft on development only and fails elsewhere.
                    'status_label' => $definition['status'] === 'live' && $active === null ? __('Unconfigured: draft only')
                        : ['live' => __('In use'), 'evaluation' => __('Evaluation only'), 'not_called' => __('Not called')][$definition['status']],
                    'configured' => ($task->source === 'owner_exception' ? __('Owner-approved exception') : __('Standard'))
                        .($this->resolver->blocked($prompt->key, $task->provider) ? ' · '.__('blocked: private data') : ''),
                    'effective' => $task->provider.' / '.$task->model,
                    'version' => $active !== null ? 'v'.$active->version : __('No active version'),
                    'knowledge' => $knowledge ? 'v'.$knowledge->version : '—',
                    'runs' => (int) ($run?->runs ?? 0), 'cost' => $run ? '$'.number_format((float) $run->cost, 4) : '—',
                    'last_success' => $run?->last_success ? (string) $run->last_success : null,
                    'failure' => $failure ? $failure->created_at.' '.$failure->error_category : null,
                ]];
            })
            ->put('planned.gbp_post_image', $this->plannedImage())
            ->sortBy('name')->all();
    }
}
