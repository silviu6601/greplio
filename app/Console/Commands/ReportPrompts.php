<?php

namespace App\Console\Commands;

use App\Models\AiActivationEvent;
use App\Models\AiBrainPrompt;
use App\Models\User;
use App\Services\GrowthReport\KeywordDiscovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Owner-authorized activation of Business Growth Report prompts. They have no research proposal,
 * so the Admin lifecycle cannot take them; the same audit event and one-active rule apply here.
 */
class ReportPrompts extends Command
{
    protected $signature = 'ai:report-prompts {action : activate or rollback} {ids* : Prompt ids} {--actor= : Admin user id} {--notes= : Authorization and evaluation reference}';

    protected $description = 'Activate or roll back Business Growth Report prompt versions';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        $actor = User::query()->find($this->option('actor'));
        if (! in_array($action, ['activate', 'rollback'], true) || ! $actor?->isAdmin() || blank($this->option('notes'))) {
            $this->error('Give activate or rollback, an admin --actor and --notes.');

            return self::FAILURE;
        }
        $prompts = AiBrainPrompt::query()->findMany($this->argument('ids'));
        $foreign = $prompts->reject(fn (AiBrainPrompt $p): bool => $p->key === KeywordDiscovery::KEY || preg_match('/^profile_assessment_\w+_v\d+$/', $p->key) === 1);
        if ($prompts->count() !== count($this->argument('ids')) || $foreign->isNotEmpty()) {
            $this->error('Only existing Business Growth Report prompts can be changed here.');

            return self::FAILURE;
        }

        DB::transaction(fn () => $prompts->each(fn (AiBrainPrompt $prompt) => $action === 'activate' ? $this->activate($prompt, $actor) : $this->rollback($prompt, $actor)));

        return self::SUCCESS;
    }

    private function activate(AiBrainPrompt $prompt, User $actor): void
    {
        if ($prompt->status === 'active') {
            return;
        }
        $previous = AiBrainPrompt::query()->where('ai_brain_feature_id', $prompt->ai_brain_feature_id)->where('key', $prompt->key)->where('status', 'active')->first();
        $previous?->forceFill(['status' => 'superseded', 'is_active' => false])->save();
        $prompt->forceFill(['status' => 'active', 'is_active' => true, 'approved_by' => $actor->getKey(), 'approved_at' => now()])->save();
        $this->record($prompt, $actor, 'activate', $previous?->getKey());
    }

    private function rollback(AiBrainPrompt $prompt, User $actor): void
    {
        if ($prompt->status !== 'active') {
            $this->warn("Prompt {$prompt->getKey()} is not active.");

            return;
        }
        $previous = AiActivationEvent::query()->where('ai_brain_prompt_id', $prompt->getKey())->where('action', 'activate')->latest('id')->value('previous_prompt_version_id');
        // Back to draft, its state before activation; the version it replaced runs again.
        $prompt->forceFill(['status' => 'draft', 'is_active' => false, 'approved_by' => null, 'approved_at' => null])->save();
        AiBrainPrompt::query()->find($previous)?->forceFill(['status' => 'active', 'is_active' => true])->save();
        $this->record($prompt, $actor, 'rollback', $previous);
    }

    private function record(AiBrainPrompt $prompt, User $actor, string $action, ?int $previous): void
    {
        AiActivationEvent::query()->create([
            'ai_brain_feature_id' => $prompt->ai_brain_feature_id, 'ai_brain_prompt_id' => $prompt->getKey(), 'actor_id' => $actor->getKey(),
            'action' => $action, 'previous_prompt_version_id' => $previous, 'notes' => (string) $this->option('notes'),
        ]);
        $this->line("{$action}: {$prompt->getKey()} {$prompt->key} v{$prompt->version}");
    }
}
