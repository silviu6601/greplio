<?php

namespace App\Console\Commands;

use App\Models\AiActivationEvent;
use App\Models\AiBrainPrompt;
use App\Services\AiBrain\AiProviderPolicy;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The recorded configuration migration of AI-ROUTING-01. A version in use that names another route gets a
 * new version with the same wording on the standard model. Old versions and execution history stay.
 */
class ApplyAiRoutingPolicy extends Command
{
    protected $signature = 'ai:apply-routing-policy {--dry-run : Show what would change and write nothing}';

    protected $description = 'Move versions in use that name another provider or model to the owner standard';

    public function handle(AiTaskResolver $resolver, AiProviderPolicy $policy, PromptRegistryService $prompts): int
    {
        $current = AiBrainPrompt::query()->with('feature')->where('status', 'active')->where('is_active', true)->orderByDesc('version')->get()
            ->unique(fn (AiBrainPrompt $prompt): string => $prompt->ai_brain_feature_id.':'.$prompt->key);
        $changed = 0;

        foreach ($current as $prompt) {
            [$provider, $model] = $resolver->proposed($prompt);
            if ($policy->allows($provider, $model, $prompt)) {
                continue;
            }
            $changed++;
            $this->line("{$prompt->feature->key}.{$prompt->key} v{$prompt->version}: {$provider}/{$model} -> ".AiProviderPolicy::PROVIDER.'/'.AiProviderPolicy::MODEL);
            if ($this->option('dry-run')) {
                continue;
            }
            DB::transaction(function () use ($prompt, $provider, $model, $prompts): void {
                $settings = array_diff_key((array) $prompt->model_settings, ['provider' => 1, 'model' => 1]);
                $next = $prompts->createDraft($prompt->feature, $prompt->key, [
                    ...$prompt->only(['title', 'purpose', 'system_template', 'user_template', 'body', 'variables', 'output_schema']),
                    'model_settings' => $settings + ['provider' => AiProviderPolicy::PROVIDER, 'model' => AiProviderPolicy::MODEL],
                ]);
                $prompt->forceFill(['status' => 'superseded', 'is_active' => false])->save();
                $next->forceFill(['status' => 'active', 'is_active' => true])->save();
                AiActivationEvent::query()->create([
                    'ai_brain_feature_id' => $prompt->ai_brain_feature_id, 'ai_brain_prompt_id' => $next->getKey(), 'action' => 'routing_migration',
                    'previous_prompt_version_id' => $prompt->getKey(),
                    'notes' => json_encode([
                        'policy' => AiProviderPolicy::VERSION, 'task' => $prompt->key,
                        'reason' => 'Owner decision of 30 December 2026: DeepSeek V4.1 Flash for every text operation. Wording unchanged.',
                        'previous' => ['prompt_id' => $prompt->getKey(), 'version' => $prompt->version, 'provider' => $provider, 'model' => $model, 'checksum' => $prompt->checksum],
                        'proposed' => ['prompt_id' => $next->getKey(), 'version' => $next->version, 'provider' => AiProviderPolicy::PROVIDER, 'model' => AiProviderPolicy::MODEL, 'checksum' => $next->checksum],
                    ], JSON_UNESCAPED_SLASHES),
                ]);
            });
        }

        $this->info($changed.($this->option('dry-run') ? ' version(s) would change.' : ' version(s) changed.'));

        return self::SUCCESS;
    }
}
