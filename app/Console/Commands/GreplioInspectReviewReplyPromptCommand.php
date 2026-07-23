<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GreplioInspectReviewReplyPromptCommand extends Command
{
    protected $signature = 'greplio:inspect-review-reply-prompt
        {--tenant= : Tenant id (required)}
        {--review= : Review id (required)}
        {--no-ai : Skip AI call, show prompt only}';

    protected $description = 'Inspect full AI prompt trace for one review. Never writes to Google.';

    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $tenantId = (int) $this->option('tenant');
        $reviewId = (int) $this->option('review');

        if ($tenantId <= 0 || $reviewId <= 0) {
            $this->error('--tenant and --review are required.');

            return self::FAILURE;
        }

        $review = Review::query()
            ->with(['latestAnalysisResult', 'tenant', 'location'])
            ->where('tenant_id', $tenantId)
            ->whereKey($reviewId)
            ->first();

        if ($review === null) {
            $this->error('Review not found.');

            return self::FAILURE;
        }

        $options = [];
        if ((bool) $this->option('no-ai')) {
            $options['no_ai'] = true;
        }

        $trace = $reviewReplyDraftService->debugPromptForReview($review, $options);
        $di = $trace['debug_input'] ?? [];

        $this->renderSectionA($di);
        $this->renderSectionB($di);
        $this->renderSectionC($di);
        $this->renderSectionD($di);
        $this->renderSectionE($di);
        $this->renderSectionF($trace);
        $this->renderSectionG($trace);
        $this->renderSectionH($trace);
        $this->renderSectionI($trace);

        return self::SUCCESS;
    }

    private function renderSectionA(array $di): void
    {
        $this->newLine();
        $this->info('=== A. REVIEW INPUT ===');
        $this->line('review_id: '.($di['review_id'] ?? 'n/a'));
        $this->line('tenant_id: '.($di['tenant_id'] ?? 'n/a'));
        $this->line('location_id: '.($di['location_id'] ?? 'n/a'));
        $this->line('rating: '.($di['rating'] ?? 'n/a'));
        $this->line('has_owner_reply: '.($di['has_owner_answer'] ? 'yes' : 'no'));
        $this->line('is_rating_only: '.($di['is_rating_only'] ? 'yes' : 'no'));
        $this->line('original_review_text: '.$this->st($di['original_review_text'] ?? null));
        $this->line('review_text: '.$this->st($di['review_text'] ?? null));
        $this->line('text_used_for_reply: '.$this->st($di['text_used_for_reply'] ?? null));
        $this->line('text_used_for_reply_source: '.($di['text_used_for_reply_source'] ?? 'n/a'));
        $this->line('language: '.($di['language'] ?? 'n/a'));
        $this->line('language_source: '.($di['language_source'] ?? 'n/a'));
        $this->line('language_conflict_detected: '.($di['language_conflict_detected'] ? 'yes' : 'no'));
    }

    private function renderSectionB(array $di): void
    {
        $this->newLine();
        $this->info('=== B. BRAND VOICE INPUT ===');
        $this->line('tone present: '.$this->yn($di['brand_voice_tone_present'] ?? false));
        if ($di['brand_voice_tone_present'] ?? false) {
            $this->line('tone value: '.($di['brand_voice_tone'] ?? 'n/a'));
        }
        $this->line('approved_phrases present: '.$this->yn($di['brand_voice_approved_phrases_present'] ?? false));
        $this->line('approved_phrases count: '.($di['brand_voice_approved_phrases_count'] ?? 0));
        if ($di['brand_voice_approved_phrases_present'] ?? false) {
            $this->line('approved_phrases: '.json_encode($di['brand_voice_approved_phrases'] ?? []));
        }
        $this->line('forbidden_phrases present: '.$this->yn($di['brand_voice_forbidden_phrases_present'] ?? false));
        $this->line('forbidden_phrases count: '.($di['brand_voice_forbidden_phrases_count'] ?? 0));
        if ($di['brand_voice_forbidden_phrases_present'] ?? false) {
            $this->line('forbidden_phrases: '.json_encode($di['brand_voice_forbidden_phrases'] ?? []));
        }
        $this->line('compliance_notes present: '.$this->yn($di['brand_voice_compliance_notes_present'] ?? false));
        if ($di['brand_voice_compliance_notes_present'] ?? false) {
            $this->line('compliance_notes: '.$di['brand_voice_compliance_notes']);
        }
        $this->line('default_apology_style present: '.$this->yn($di['brand_voice_default_apology_style_present'] ?? false));
        if ($di['brand_voice_default_apology_style_present'] ?? false) {
            $this->line('default_apology_style: '.$di['brand_voice_default_apology_style']);
        }
    }

    private function renderSectionC(array $di): void
    {
        $this->newLine();
        $this->info('=== C. AI SETTINGS INPUT ===');
        $this->line('ai_enabled_resolved: '.$this->yn($di['ai_enabled_resolved'] ?? false));
        $this->line('ai_enabled_source: '.($di['ai_enabled_source'] ?? 'n/a'));
        $this->line('ai_disabled_reason: '.($di['ai_disabled_reason'] ?? 'none'));
        $this->line('provider: '.($di['provider'] ?? 'n/a'));
        $this->line('model: '.($di['model'] ?? 'n/a'));
        $this->line('reasoning_effort: '.($di['reasoning_effort'] ?? 'n/a'));
        $this->line('max_output_tokens: '.($di['max_output_tokens'] ?? 'null (unlimited)'));
        $this->line('force_used: '.$this->yn($di['force_used'] ?? false));
        $this->line('generation_trigger: '.($di['generation_trigger'] ?? 'n/a'));
    }

    private function renderSectionD(array $di): void
    {
        $this->newLine();
        $this->info('=== D. HIGHLIGHTS / ASPECTS INPUT ===');
        $this->line('review_aspects_in_prompt: '.$this->yn($di['review_aspects_in_prompt'] ?? false));
        $this->line('raw_provider_aspects: '.json_encode($di['review_aspects_raw'] ?? []));
        $this->line('safe_aspects (Food/Service/Atmosphere): '.json_encode($di['review_aspects_safe'] ?? []));
        $this->line('weak_metadata_aspects: '.json_encode($di['review_aspects_weak'] ?? []));
        $this->line('trusted_review_highlights: '.json_encode($di['review_highlights_trusted'] ?? []));
        $this->line('review_text_positive_highlights: '.json_encode($di['review_text_positive_highlights'] ?? []));
        $this->line('review_text_improvement_highlights: '.json_encode($di['review_text_improvement_highlights'] ?? []));
    }

    private function renderSectionE(array $di): void
    {
        $this->newLine();
        $this->info('=== E. ANTI-REPETITION / STYLE INPUT ===');
        $c = $di['recent_suggested_replies_count'] ?? 0;
        $this->line('recent_suggested_replies count: '.$c);
        if ($c > 0) {
            foreach (($di['recent_suggested_replies'] ?? []) as $i => $r) {
                $this->line("  [{$i}] ".Str::limit((string) $r, 120));
            }
        }
        $c = $di['manual_style_example_openings_count'] ?? 0;
        $this->line('manual_style_example_openings count: '.$c);
        if ($c > 0) {
            foreach (($di['manual_style_example_openings'] ?? []) as $i => $o) {
                $this->line("  [{$i}] ".Str::limit((string) $o, 120));
            }
        }
        $this->line('strategy: '.($di['strategy'] ?? 'n/a'));
        $this->line('risk_level: '.($di['risk_level'] ?? 'n/a'));
        $this->line('requires_approval: '.$this->yn($di['requires_approval'] ?? false));
        $this->line('requires_human_escalation: '.$this->yn($di['requires_human_escalation'] ?? false));
    }

    private function renderSectionF(array $trace): void
    {
        $this->newLine();
        $this->info('=== F. FINAL PROMPTS SENT TO AI ===');
        $this->line('--- SYSTEM PROMPT ---');
        $sp = $trace['debug_system_prompt'] ?? '';
        $this->line($sp !== '' ? $sp : '(not available — provider may not be OpenAI or no-ai mode)');
        $this->line('--- USER PROMPT ---');
        $up = $trace['debug_user_prompt'] ?? '';
        $this->line($up !== '' ? $up : '(not available)');
    }

    private function renderSectionG(array $trace): void
    {
        $this->newLine();
        $this->info('=== G. AI RESULT ===');
        $this->line('provider_attempted: '.$this->yn($trace['provider_attempted'] ?? false));
        $this->line('provider_succeeded: '.$this->yn($trace['provider_succeeded'] ?? false));
        $this->line('model: '.($trace['model'] ?? 'n/a'));
        if (! ($trace['provider_succeeded'] ?? false)) {
            $this->line('openai_status: '.($trace['openai_status'] ?? 'n/a'));
            $this->line('openai_error_code: '.($trace['openai_error_code'] ?? 'n/a'));
            $this->line('openai_safe_message: '.($trace['openai_safe_message'] ?? 'n/a'));
        }
        $this->line('draft_text (sanitized): '.Str::limit((string) ($trace['draft_text'] ?? ''), 300));
    }

    private function renderSectionH(array $trace): void
    {
        $this->newLine();
        $this->info('=== H. EVALUATOR RESULT ===');
        $this->line('fallback_used: '.$this->yn($trace['fallback_used'] ?? false));
        $this->line('fallback_reason: '.($trace['fallback_reason'] ?? 'none'));
        $this->line('unsupported_terms: '.json_encode($trace['unsupported_terms'] ?? []));
        $this->line('grounding_warnings: '.json_encode($trace['grounding_warnings'] ?? []));
        $this->line('soft_unsupported_terms: '.json_encode($trace['soft_unsupported_terms'] ?? []));
    }

    private function renderSectionI(array $trace): void
    {
        $this->newLine();
        $this->info('=== I. FINAL RESULT ===');
        $gs = $trace['generation_source'] ?? 'unknown';
        $this->line('generation_source: '.$gs);
        $this->line('fallback_used: '.$this->yn($trace['fallback_used'] ?? false));
        $this->line('fallback_reason: '.($trace['fallback_reason'] ?? 'none'));
        $this->line('google_api_calls: 0');
        $this->line('source_display: '.match ($gs) {
            'ai' => 'A', 'fallback' => 'F', 'manual' => 'M', default => 'U'
        });
    }

    private function yn(bool $v): string
    {
        return $v ? 'yes' : 'no';
    }

    private function st(?string $text): string
    {
        if ($text === null || $text === '') {
            return '(empty)';
        }

        return Str::limit(trim($text), 500);
    }
}
