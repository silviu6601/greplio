<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Services\Greplio\ReviewReplies\OpenAiReviewReplyDiagnostics;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:test-ai-reply-draft {--review-id=} {--tenant-id=} {--provider=} {--save} {--dry-run}')]
#[Description('Safely smoke test one review reply draft generation without posting externally.')]
class GreplioTestAiReplyDraftCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService, OpenAiReviewReplyDiagnostics $openAiDiagnostics): int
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
        $explicitDryRun = (bool) $this->option('dry-run');

        if ($effectiveProvider === 'openai' && ! $explicitDryRun && ! $this->openAiDraftsAreEnabledAndConfigured($openAiDiagnostics)) {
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

        $options = $this->generationOptions($provider, $explicitDryRun);
        $shouldSave = (bool) $this->option('save') && ! $explicitDryRun;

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
                'failure_reason' => data_get($draft->metadata, 'failure_reason'),
                'fallback_reason' => data_get($draft->metadata, 'fallback_reason'),
                'openai_status' => data_get($draft->metadata, 'openai_status'),
                'openai_error_code' => data_get($draft->metadata, 'openai_error_code'),
                'openai_safe_message' => data_get($draft->metadata, 'openai_safe_message'),
                'openai_response_shape' => data_get($draft->metadata, 'openai_response_shape'),
                'unsupported_terms' => data_get($draft->metadata, 'unsupported_terms', []),
                'risk_level' => $draft->risk_level,
            ];
        } else {
            $summary = $reviewReplyDraftService->previewDraftForReview($review, $options);

            if ($explicitDryRun && $effectiveProvider === 'openai') {
                $summary['fallback_used'] = true;
                $summary['ai_attempted'] = false;
                $summary['failure_reason'] = 'dry_run_skips_external_ai';
                $summary['fallback_reason'] = 'dry_run_skips_external_ai';
                $summary['openai_status'] = null;
                $summary['openai_error_code'] = null;
                $summary['openai_safe_message'] = null;
                $summary['openai_response_shape'] = null;
                $summary['unsupported_terms'] = [];
            }
        }

        $this->line('Review ID: '.$review->id);
        $this->line('Location ID: '.$review->location_id);
        $this->line('Rating: '.($review->rating ?? 'unknown'));
        $this->line('Risk level: '.($summary['risk_level'] ?: 'unknown'));
        $this->line('Provider: '.$summary['provider']);
        $this->line('Fallback used: '.($summary['fallback_used'] ? 'yes' : 'no'));
        $fallbackReason = $summary['fallback_reason'] ?? $summary['failure_reason'] ?? null;

        if ($summary['fallback_used']) {
            $this->line('Fallback reason: '.($fallbackReason ?: 'unknown'));
            $this->line('OpenAI status: '.($summary['openai_status'] ?: 'unknown'));
            $this->line('OpenAI error code: '.($summary['openai_error_code'] ?: 'unknown'));
            $this->line('OpenAI safe message: '.($summary['openai_safe_message'] ?: 'unknown'));
        }

        if ($this->getOutput()->isVerbose()) {
            $safeConfig = $openAiDiagnostics->safeConfig();

            $this->line('requested_provider: '.($provider ?: 'config'));
            $this->line('configured_provider: '.$safeConfig['configured_provider']);
            $this->line('ai_enabled: '.($safeConfig['ai_enabled'] ? 'yes' : 'no'));
            $this->line('has_api_key: '.($safeConfig['has_api_key'] ? 'yes' : 'no'));
            $this->line('has_model: '.($safeConfig['has_model'] ? 'yes' : 'no'));
            $this->line('model: '.$safeConfig['model']);
            $this->line('base_url: '.$safeConfig['base_url']);
            $this->line('dry_run: '.($explicitDryRun ? 'yes' : 'no'));
            $this->line('save: '.((bool) $this->option('save') ? 'yes' : 'no'));
            $unsupportedTerms = is_array($summary['unsupported_terms'] ?? null) ? $summary['unsupported_terms'] : [];

            $this->line('grounding_fallback_used: '.($fallbackReason === 'openai_unsupported_details' ? 'yes' : 'no'));

            if ($fallbackReason === 'openai_unsupported_details') {
                $this->line('fallback_reason: openai_unsupported_details');
                $this->line('unsupported_terms: '.(count($unsupportedTerms) > 0 ? implode(',', $unsupportedTerms) : 'none'));
            }

            if (in_array($fallbackReason, [
                'openai_empty_response',
                'openai_incomplete',
                'openai_incomplete_max_output_tokens',
                'openai_incomplete_content_filter',
            ], true)) {
                $shape = is_array($summary['openai_response_shape'] ?? null) ? $summary['openai_response_shape'] : [];

                $this->line('fallback_reason: '.($fallbackReason ?? 'unknown'));
                $this->line('response_has_output: '.((bool) ($shape['response_has_output'] ?? false) ? 'yes' : 'no'));
                $this->line('output_item_count: '.(int) ($shape['output_item_count'] ?? 0));
                $this->line('content_item_count: '.(int) ($shape['content_item_count'] ?? 0));
                $this->line('content_types: '.(count($shape['content_types'] ?? []) > 0 ? implode(',', $shape['content_types']) : 'none'));
                $this->line('response_status: '.($shape['status'] ?? 'unknown'));
                $this->line('incomplete_reason: '.($shape['incomplete_reason'] ?? 'unknown'));
                $this->line('finish_reason: '.($shape['finish_reason'] ?? 'unknown'));
                $this->line('max_output_tokens_sent: '.($shape['max_output_tokens_sent'] ?? 'unknown'));
                $this->line('reasoning_effort: '.($shape['reasoning_effort'] ?? 'unknown'));
            }
        }

        $this->line('Draft preview: '.$this->safePreview((string) $summary['draft_text']));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function generationOptions(?string $provider, bool $dryRun): array
    {
        $options = [];

        if ($dryRun && $provider === 'openai') {
            $options['provider'] = 'rule_based';

            return $options;
        }

        if ($provider !== null) {
            $options['provider'] = $provider;
        }

        return $options;
    }

    private function openAiDraftsAreEnabledAndConfigured(OpenAiReviewReplyDiagnostics $openAiDiagnostics): bool
    {
        return (bool) config('services.greplio.ai_reply_drafts_enabled', false)
            && filled($openAiDiagnostics->apiKey())
            && filled($openAiDiagnostics->model());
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
