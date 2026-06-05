<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:test-ai-reply-draft {--review-id=} {--tenant-id=} {--provider=} {--save} {--dry-run}')]
#[Description('Safely smoke test one review reply draft generation without posting externally.')]
class GreplioTestAiReplyDraftCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $provider = filled($this->option('provider')) ? (string) $this->option('provider') : null;

        if ($provider !== null && ! in_array($provider, ['rule_based', 'openai'], true)) {
            $this->error('The --provider option must be rule_based or openai.');

            return self::INVALID;
        }

        if (! filled($this->option('tenant-id')) || ! filled($this->option('review-id'))) {
            $this->error('Both --tenant-id and --review-id are required.');

            return self::INVALID;
        }

        $effectiveProvider = $provider ?: (string) config('services.greplio.reply_draft_provider', 'rule_based');

        if ($effectiveProvider === 'openai' && ! $this->openAiDraftsAreEnabledAndConfigured()) {
            $this->error('OpenAI reply draft smoke tests require GREPLIO_AI_REPLY_DRAFTS_ENABLED=true, an API key, and a reply model.');

            return self::FAILURE;
        }

        $review = Review::query()
            ->with(['latestAnalysisResult', 'tenant', 'location'])
            ->where('tenant_id', (int) $this->option('tenant-id'))
            ->whereKey((int) $this->option('review-id'))
            ->first();

        if ($review === null) {
            $this->error('No review was found for the provided tenant and review id.');

            return self::FAILURE;
        }

        $options = $this->generationOptions($provider);
        $shouldSave = (bool) $this->option('save') && ! (bool) $this->option('dry-run');

        if ($shouldSave) {
            $analysisResult = $review->latestAnalysisResult;
            $draft = $analysisResult === null
                ? $reviewReplyDraftService->createDraftForReview($review, $options)
                : $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($analysisResult, force: true, options: $options);

            if ($draft === null) {
                $this->error('No draft was generated for the selected review.');

                return self::FAILURE;
            }

            $summary = [
                'draft_text' => $draft->draft_text,
                'provider' => (string) $draft->source,
                'fallback_used' => (bool) data_get($draft->metadata, 'fallback_used', false),
                'risk_level' => $draft->risk_level,
            ];
        } else {
            $summary = $reviewReplyDraftService->previewDraftForReview($review, $options);
        }

        $this->line('Review ID: '.$review->id);
        $this->line('Location ID: '.$review->location_id);
        $this->line('Rating: '.($review->rating ?? 'unknown'));
        $this->line('Risk level: '.($summary['risk_level'] ?: 'unknown'));
        $this->line('Provider: '.$summary['provider']);
        $this->line('Fallback used: '.($summary['fallback_used'] ? 'yes' : 'no'));
        $this->line('Draft preview: '.$this->safePreview((string) $summary['draft_text']));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function generationOptions(?string $provider): array
    {
        $options = [];

        if ($provider !== null) {
            $options['provider'] = $provider;
        }

        return $options;
    }

    private function openAiDraftsAreEnabledAndConfigured(): bool
    {
        return (bool) config('services.greplio.ai_reply_drafts_enabled', false)
            && filled(config('services.greplio.openai_api_key'))
            && filled(config('services.greplio.openai_reply_model'));
    }

    private function safePreview(string $draftText): string
    {
        $draftText = preg_replace('/https?:\/\/\S+/i', '[redacted-url]', $draftText) ?? $draftText;
        $draftText = preg_replace('/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|cookie|session[_-]?id|csrf[_-]?token|password)\s*[:=]\s*\S+/i', '$1=[redacted]', $draftText) ?? $draftText;
        $draftText = preg_replace('/([?&](?:token|access_token|refresh_token|api_key|session|session_id|csrf|csrf_token)=)[^&\s]+/i', '$1[redacted]', $draftText) ?? $draftText;
        $draftText = preg_replace('/\s+/', ' ', $draftText) ?? $draftText;

        return Str::limit(trim($draftText), 240);
    }
}
