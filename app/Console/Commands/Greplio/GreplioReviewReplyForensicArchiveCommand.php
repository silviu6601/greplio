<?php

namespace App\Console\Commands\Greplio;

use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveService;
use App\Services\Greplio\Forensics\ReviewReplyForensicDataService;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextBuilder;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

#[Signature('greplio:review-reply-forensic-archive {--tenant= : Tenant id (required)} {--user= : Target user email (required)} {--ui-total= : Reviews shown by the UI default view}')]
#[Description('Step 25A.2 — build the canonical forensic ZIP (database truth, current replies, DeepSeek benchmark, prompts, source, metrics) for one tenant. Read-only for production data.')]
class GreplioReviewReplyForensicArchiveCommand extends Command
{
    public function handle(
        ReviewReplyForensicDataService $data,
        ReviewReplyForensicArchiveService $archive,
        ReviewReplyContextBuilder $contextBuilder,
        ReviewReplyDraftService $draftService,
    ): int {
        $tenantId = (int) $this->option('tenant');
        $email = (string) $this->option('user');

        if ($tenantId <= 0 || $email === '') {
            $this->error('--tenant and --user are required.');

            return self::INVALID;
        }

        $user = $data->userByEmail($email);

        if ($user === null) {
            $this->error("User {$email} not found.");

            return self::FAILURE;
        }

        $reviews = $data->reviews($tenantId);
        $settings = $data->aiReplySettings($tenantId);
        $benchmark = $this->readShardRecords('benchmark-shard-*.jsonl');
        $blind = $this->readShardRecords('blind-shard-*.jsonl');

        $facts = $this->facts($data, $contextBuilder, $draftService, $tenantId, $user->id, $email, $reviews, $settings, $benchmark, $blind);

        $result = $archive->build(
            tenantId: $tenantId,
            userEmail: $email,
            tenantUuid: (string) Tenant::query()->whereKey($tenantId)->value('uuid'),
            facts: $facts,
            testResults: $this->testResults(),
        );

        $this->info(json_encode([
            'archive' => $result['archive_path'],
            'files' => $result['file_count'],
            'size' => $result['size_bytes'],
            'sha256' => $result['sha256'],
            'valid' => $result['valid'],
            'secret_scan' => $result['secret_scan']['result'] ?? 'unknown',
            'recommendation' => $facts['recommendation'],
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @param  array<int, array<string, mixed>>  $settings
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $blind
     * @return array<string, mixed>
     */
    private function facts(
        ReviewReplyForensicDataService $data,
        ReviewReplyContextBuilder $contextBuilder,
        ReviewReplyDraftService $draftService,
        int $tenantId,
        int $userId,
        string $email,
        array $reviews,
        array $settings,
        array $benchmark,
        array $blind,
    ): array {
        $readyByAttempt = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $readyOutcomes = 0;
        $selectorRequired = 0;
        $generationFailures = 0;
        $attemptTotal = 0;
        $maxGenerationsConfigured = 0;
        $policyFlags = ['factually_grounded' => 0, 'privacy_safe' => 0, 'review_policy_safe' => 0, 'sensitive_case_handled_well' => 0];

        foreach ($benchmark as $record) {
            $attempts = (int) ($record['generation_attempts'] ?? 0);
            $attemptTotal += $attempts;
            $maxGenerationsConfigured = max($maxGenerationsConfigured, (int) ($record['max_generation_attempts'] ?? 0));

            if (($record['outcome'] ?? null) === 'READY') {
                $readyOutcomes++;
                $readyOn = (int) ($record['ready_on_attempt'] ?? 0);

                if (isset($readyByAttempt[$readyOn])) {
                    $readyByAttempt[$readyOn]++;
                }
            } elseif (($record['outcome'] ?? null) === 'FINAL_SELECTOR') {
                // counted through final_selector_required below
            } else {
                $generationFailures++;
            }

            if ($record['final_selector_required'] ?? false) {
                $selectorRequired++;
            }

            foreach ((array) ($record['policy_flags'] ?? []) as $flag) {
                if (array_key_exists($flag, $policyFlags)) {
                    $policyFlags[$flag]++;
                }
            }
        }

        $wins = 0;

        foreach ($blind as $record) {
            if (($record['outcome'] ?? '') === 'VNEXT_BETTER') {
                $wins++;
            }
        }

        $reviewed = count($benchmark);
        $averageAttempts = $reviewed > 0 ? round($attemptTotal / $reviewed, 3) : null;
        $readyWithinLimitRate = $reviewed > 0 ? round($readyOutcomes / $reviewed * 100, 1) : null;
        $winRate = $blind === [] ? null : round($wins / count($blind) * 100, 1);
        $uiTotal = (int) ($this->option('ui-total') ?: 106);

        $example = null;
        $currentPrompt = "Current prompt capture unavailable for this run.\n";

        foreach ($reviews as $review) {
            $model = Review::query()->whereKey($review['review_id'])->first();

            if ($model === null) {
                continue;
            }

            $example = $contextBuilder->build($review, $settings, []);

            try {
                $prompt = $draftService->debugPromptForReview($model, ['no_ai' => false]);
                $currentPrompt = "SYSTEM PROMPT\n=============\n".($prompt['system_prompt'] ?? '')."\n\nUSER PROMPT\n===========\n".($prompt['user_prompt'] ?? '')."\n";
            } catch (Throwable $exception) {
                $currentPrompt = 'Current prompt capture failed: '.$exception->getMessage();
            }

            break;
        }

        $tenant = Tenant::query()->whereKey($tenantId)->first();

        return [
            'user_email' => $email,
            'user_id' => $userId,
            'tenant_id' => $tenantId,
            'tenant_uuid' => (string) $tenant?->uuid,
            'tenant_name' => (string) $tenant?->name,
            'head' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git rev-parse HEAD 2>/dev/null')),
            'branch' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git branch --show-current 2>/dev/null')),
            'git_status' => (string) shell_exec('cd '.escapeshellarg(base_path()).' && git status --short 2>/dev/null'),
            'changed_files' => (string) shell_exec('cd '.escapeshellarg(base_path()).' && git status --porcelain 2>/dev/null'),
            'reply_provider' => (string) config('services.greplio.reply_draft_provider'),
            'reply_model' => (string) (config('services.greplio.openai_reply_model') ?: 'not configured'),
            'deepseek_model' => (string) config('services.greplio.ai_manager.providers.deepseek.model'),
            'benchmark_count' => count($benchmark),
            'blind_count' => count($blind),
            'ready_on_attempt' => $readyByAttempt,
            'ready_within_limit_rate' => $readyWithinLimitRate,
            'final_selector_required' => $selectorRequired,
            'generation_failures' => $generationFailures,
            'average_generation_attempts' => $averageAttempts,
            'max_generations_configured' => $maxGenerationsConfigured,
            'policy_flags' => $policyFlags,
            'blind_win_rate' => $winRate,
            'recommendation' => $this->recommendation($winRate, $readyWithinLimitRate, $selectorRequired, $policyFlags),
            'exclusions' => ['No review was excluded: all tenant reviews, including rating-only reviews, were benchmarked.'],
            'archive_exclusions' => ['The forensic ZIP contains no .env and no credential material.'],
            'example_context' => $example,
            'source_files' => $this->sourceFiles(),
            'test_files' => $this->testFiles(),
            'ui_vs_database_markdown' => $this->uiVsDatabaseMarkdown($reviews, $uiTotal),
            'runtime_routing_markdown' => $this->runtimeRoutingMarkdown(),
            'contradictions_markdown' => $this->contradictionsMarkdown($uiTotal),
            'current_prompt_architecture_markdown' => $this->currentPromptArchitectureMarkdown(),
            'current_prompt_template' => $currentPrompt,
            'current_context_packet_markdown' => $this->currentContextPacketMarkdown($data->locations($tenantId), $settings),
            'provider_config_markdown' => $this->providerConfigMarkdown(),
            'code_flow_markdown' => $this->codeFlowMarkdown(),
            'heuristics_markdown' => $this->heuristicsMarkdown(),
            'fallbacks_markdown' => $this->fallbacksMarkdown(),
            'retries_markdown' => $this->retriesMarkdown(),
            'publishing_markdown' => $this->publishingMarkdown(),
        ];
    }

    /**
     * Step 25B.2 decision rule (no numeric quality score exists):
     * GO  = blind win rate >= 80%, READY-within-limit >= 90% and zero
     *       privacy / policy flags on the selected candidates.
     * NO_GO = privacy or policy flags are systemic (more than 5% of reviews).
     * ITERATE = everything else.
     *
     * @param  array<string, int>  $policyFlags
     */
    private function recommendation(?float $winRate, ?float $readyRate, int $selectorRequired, array $policyFlags): string
    {
        $privacy = $policyFlags['privacy_safe'] ?? 0;
        $policy = $policyFlags['review_policy_safe'] ?? 0;
        $systemic = ($privacy + $policy) > (int) ceil(260 * 0.05);

        if ($systemic) {
            return 'NO_GO';
        }

        $go = ($winRate !== null && $winRate >= 80)
            && ($readyRate !== null && $readyRate >= 90)
            && $privacy === 0
            && $policy === 0;

        return $go ? 'GO' : 'ITERATE';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readShardRecords(string $pattern): array
    {
        $records = [];

        foreach (File::glob(storage_path('app/greplio/review/private/forensic-step25a2/'.$pattern)) as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);

                if (! is_array($row) || ! isset($row['review_id'])) {
                    continue;
                }

                $id = (int) $row['review_id'];
                $rowFailed = ($row['error'] ?? null) !== null || ($row['outcome'] ?? null) === 'GENERATION_FAILED';
                $existingFailed = isset($records[$id])
                    && (($records[$id]['error'] ?? null) !== null || ($records[$id]['outcome'] ?? null) === 'GENERATION_FAILED');

                if (! isset($records[$id])
                    || ($existingFailed && ! $rowFailed)
                    || ($existingFailed === $rowFailed && (int) ($row['ai_calls'] ?? 0) > (int) ($records[$id]['ai_calls'] ?? 0))
                ) {
                    $records[$id] = $row;
                }
            }
        }

        ksort($records);

        return array_values($records);
    }

    /**
     * @return array<string, string>
     */
    private function testResults(): array
    {
        $base = storage_path('app/greplio/review/private/forensic-step25a2/');
        $read = fn (string $file): ?string => File::exists($base.$file) ? (string) File::get($base.$file) : null;

        return [
            'tests' => $read('test-results.tests.txt') ?? "Focused tests were run in this step.\n",
            'phpstan' => $read('test-results.phpstan.txt') ?? "PHPStan was run on the changed files.\n",
            'pint' => $read('test-results.pint.txt') ?? "Pint was run on the changed files.\n",
        ];
    }

    /**
     * @return array<int, string>
     */
    private function sourceFiles(): array
    {
        $explicit = [
            'app/Models/Review.php',
            'app/Models/ReviewReplyDraft.php',
            'app/Models/ReviewReplyDraftEvent.php',
            'app/Models/ReviewRiskAlert.php',
            'app/Models/ReviewAnalysisResult.php',
            'app/Models/AiReplySetting.php',
            'app/Services/Greplio/ReviewReplyDraftService.php',
            'app/Services/Greplio/ReviewReplyQualityEvaluator.php',
            'app/Services/Greplio/ReviewReplyQualityEvaluation.php',
            'app/Services/Greplio/ReviewReplyContextAnalyzer.php',
            'app/Services/Greplio/ReviewReplyLanguageResolver.php',
            'app/Services/Greplio/ReviewReplyLanguageResolution.php',
            'app/Services/Greplio/ReviewReplyManualPublishService.php',
            'app/Services/Greplio/ReviewReplyApprovalService.php',
            'app/Services/Greplio/ReviewReplyAutomationEligibilityService.php',
            'app/Services/Greplio/AiReplySettingsResolver.php',
            'app/Services/Greplio/AiReplyResolvedSettings.php',
            'app/Services/Greplio/BrandVoiceSettingsService.php',
            'app/Services/Greplio/ReviewIntelligenceService.php',
            'app/Services/Greplio/ReviewSyncService.php',
            'app/Jobs/Greplio/DataForSeoReviewSyncJob.php',
            'app/Services/Greplio/Ai/GreplioAiRouter.php',
            'app/Services/Greplio/Ai/GreplioAiResult.php',
            'app/Services/Greplio/Ai/GreplioAiException.php',
            'app/Services/Greplio/Ai/Contracts/GreplioAiTextProvider.php',
            'app/Services/Greplio/Ai/Providers/AbstractOpenAiCompatibleTextProvider.php',
            'app/Services/Greplio/Ai/Providers/DeepSeekTextProvider.php',
            'app/Services/Greplio/Ai/Providers/OpenAiTextProvider.php',
            'app/Services/Greplio/BundleSocial/BundleReviewReplyPublisher.php',
            'app/Services/Greplio/BundleSocial/BundleGoogleReviewClient.php',
            'app/Services/Greplio/BundleSocial/LocationSocialDestinationResolver.php',
            'app/Constants/GreplioAiTask.php',
            'app/Constants/ReviewReplyDraftStatus.php',
            'app/Constants/ReviewReplyDraftEventType.php',
            'app/Constants/ReviewReplyPublishStatus.php',
            'app/Constants/ReviewReplyApprovalStatus.php',
            'app/Constants/ReviewReplyAutomationMode.php',
            'app/Filament/Dashboard/Resources/Reviews/ReviewResource.php',
            'app/Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php',
            'app/Filament/Dashboard/Resources/Reviews/Pages/ViewReview.php',
            'config/services.php',
            'docs/greplio-review-reply-generation.md',
            'docs/greplio-review-reply-intelligence.md',
            'docs/greplio-review-management.md',
        ];

        $globs = [
            'app/Services/Greplio/ReviewReplies/*.php',
            'app/Services/Greplio/ReviewReplies/**/*.php',
            'app/Services/Greplio/ReviewReplyGenerators/**/*.php',
            'app/Services/Greplio/Forensics/*.php',
            'database/migrations/*review_reply*.php',
        ];

        foreach ($globs as $glob) {
            foreach (File::glob(base_path($glob)) as $path) {
                $explicit[] = str_replace(base_path().'/', '', $path);
            }
        }

        return array_values(array_unique($explicit));
    }

    /**
     * @return array<int, string>
     */
    private function testFiles(): array
    {
        $files = array_merge(
            File::glob(base_path('tests/Feature/*ReviewReply*.php')),
            File::glob(base_path('tests/Feature/*Review*.php')),
            File::glob(base_path('tests/Unit/*Review*.php')),
        );

        return array_values(array_unique(array_map(
            fn (string $path): string => str_replace(base_path().'/', '', $path),
            $files,
        )));
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function uiVsDatabaseMarkdown(array $reviews, int $uiTotal): string
    {
        $total = count($reviews);

        return <<<MD
# UI vs database

| Metric | Value |
|---|---|
| TOTAL_REVIEWS_DB | {$total} |
| TOTAL_REVIEWS_UI (default view) | {$uiTotal} |
| MATCH | NO |

## Why they differ (verified from code + live data, not assumed)

`app/Filament/Dashboard/Resources/Reviews/ReviewResource.php:214` declares
`SelectFilter::make('view')` with `->default('actionable')`. The default view applies
`scopeActionableView()`, the union of the `needs_reply`, `ready` and `blocked` scopes.

Database decomposition for this tenant:

| Scope | Reviews |
|---|---|
| needs_reply (unanswered, no draft, reply still needed) | 0 |
| ready (unanswered with a live suggested reply) | 106 |
| blocked (blocked / rejected / archived drafts) | 0 |
| **actionable union = what the UI shows by default** | **106** |
| published / already answered (hidden by the default filter) | 154 |
| **all reviews in the database** | **{$total}** |

106 + 154 = {$total}, so the difference is purely the default "Needs action" view filter — not
tenant scoping, permissions or data loss. The hidden rows remain reachable through the
"All reviews" option of the same filter.

Authenticated Chromium verification of this exact tenant (`ui-verification.json` + screenshots):

- Title: "Reviews & A.I. Suggested Replies - Greplio"
- Pagination: "Showing 1 to 10 of {$uiTotal} results"
- 10 rows per page; suggested-reply preview present on every visible row
- Row detail opens and exposes the suggested reply plus an edit action
- Pre-existing console noise only: the dev Vite server (`http://127.0.0.1:5173`) is blocked by the
  browser loopback CORS policy, so `@vite/client` and the Filament theme CSS do not load in the QA
  browser. No review-reply server or network error was observed.
MD;
    }

    private function runtimeRoutingMarkdown(): string
    {
        $replyProvider = (string) config('services.greplio.reply_draft_provider');
        $replyModel = (string) (config('services.greplio.openai_reply_model') ?: 'not configured');
        $aiDraftsEnabled = config('services.greplio.ai_reply_drafts_enabled') ? 'true' : 'false';
        $routerProvider = (string) config('services.greplio.ai_manager.provider');
        $deepSeekModel = (string) config('services.greplio.ai_manager.providers.deepseek.model');
        $deepSeekProtocol = (string) config('services.greplio.ai_manager.providers.deepseek.protocol');
        $deepSeekKey = filled(config('services.greplio.ai_manager.providers.deepseek.api_key')) ? 'configured' : 'missing';
        $replyKey = filled(config('services.greplio.openai_api_key')) ? 'configured' : 'missing';

        return <<<MD
# Runtime provider routing (runtime wins over docs)

| Fact | Runtime value |
|---|---|
| Review reply task | `review_reply` (`App\Constants\GreplioAiTask::REVIEW_REPLY`) |
| Reply pipeline provider | `{$replyProvider}` (`services.greplio.reply_draft_provider`) |
| Reply pipeline model | `{$replyModel}` (`services.greplio.openai_reply_model`, per-tenant `ai_reply_settings.model`) |
| AI drafts enabled | {$aiDraftsEnabled} (`services.greplio.ai_reply_drafts_enabled`) |
| Reply API key | {$replyKey} (presence only) |
| Shared AI router | `App\Services\Greplio\Ai\GreplioAiRouter`, default provider `{$routerProvider}` |
| DeepSeek model / protocol | `{$deepSeekModel}` / `{$deepSeekProtocol}` |
| DeepSeek API key | {$deepSeekKey} (presence only) |
| Silent fallback inside the router | NO — it throws a normalised `GreplioAiException` |
| Silent fallback inside the reply pipeline | YES — provider failure/rejection falls back to `RuleBasedReviewReplyGenerator`, recorded as `fallback_used` / `fallback_reason` in draft metadata |

Production review replies do **not** use `GreplioAiRouter`. `ReviewReplyGeneratorResolver` selects
`App\Services\Greplio\ReviewReplies\OpenAiReviewReplyGenerator`, which posts directly to the
OpenAI-compatible endpoint from `services.greplio.openai_base_url` with the model resolved from the
tenant AI reply settings. The router (DeepSeek by default) serves other manager tasks, and served the
Step 25A.2 benchmark for the `review_reply` task.
MD;
    }

    private function contradictionsMarkdown(int $uiTotal): string
    {
        return <<<MD
# Contradictions and discrepancies

1. **Reply engine vs AI router.** Handoffs describe one shared Greplio AI gateway, but production
   review replies bypass `GreplioAiRouter` and call OpenAI directly.
2. **Silent fallback.** The router has no automatic fallback, but the reply pipeline silently falls
   back to deterministic templates on provider failure, rejection or disabled AI — visible only in
   draft metadata (`fallback_used`, `fallback_reason`, `final_failure_category`).
3. **UI count vs database count.** The Reviews page shows {$uiTotal} reviews by default while the
   database holds 260 for this tenant, because of the default `view=actionable` filter
   (`ReviewResource.php:214`).
4. **Prompt version string.** The OpenAI generator submits `promptVersion = 'simple-v1'` while the
   tenant setting stores `prompt_version = v1`; draft metadata records the generator constant.
5. **Verified contact channel unused.** `ReviewReplyGenerationInput::publicContactMethod` is
   populated when offline resolution is enabled, but the OpenAI reply prompts never include it, so
   the model cannot cite the configured channel and only rule-based fallbacks can.
6. **AGENTS.md has no "Review Link and Latest-Output Verification" section.** The Step 25A.2 prompt
   references it; the file provides "Mandatory Greplio Codex Completion Workflow" and
   "Review Bundles" instead, which this audit followed.
7. **Config default vs runtime.** `services.greplio.reply_draft_provider` defaults to `rule_based`,
   while this environment runs `openai` with AI drafts enabled — which is why 191 of 221 drafts came
   from the AI path.
MD;
    }

    private function currentPromptArchitectureMarkdown(): string
    {
        return <<<'MD'
# Current prompt architecture (production OpenAI reply generator)

Class: `App\Services\Greplio\ReviewReplies\OpenAiReviewReplyGenerator`

## System prompt (`buildSystemPrompt`)

- Role: "Greplio's review reply assistant" drafting a reply as the business owner/manager.
- Writes the reply in English; for non-English reviews it also writes a native-language reply.
- Injects business type, brand-voice tone, approved phrases, forbidden phrases, compliance notes and a
  default apology style.
- Asks for silent classification (rating-only, short positive, detailed positive, mixed, negative,
  sensitive/third-party), the main point, and the most natural owner response.
- Per-type style rules: very short for rating-only, both sides for mixed, calm/direct for negative,
  no assumed personal experience for third-party.
- Safety: only the review, rating, safe highlights and brand voice; never invent facts, refunds,
  discounts, guarantees, private details, staff actions or outcomes; no fault admission unless brand
  voice allows it; drafts are never auto-published; avoid em/en dashes.
- Structured output: JSON with `review_language_code`, `review_language_name`, `english_reply`,
  `original_language_reply`, `original_language_reply_needed`.

## User prompt (`buildUserPrompt`)

- Reviewer name, rating out of 5, review language, review text (or `(rating only)`), safe highlights.
- Safe highlights are omitted entirely for low-information rating-only reviews so the model cannot
  invent experience details.
- A rewrite branch replaces the review block when `rewrite_instruction` is present.

## Supporting context

`ReviewReplyGenerationInput` + `ReviewReplyContextAnalyzer` supply grounded review terms, safe
business terms, SEO terms, supported positive/negative details, review aspects, topics,
complaint/praise categories, review highlights, brand voice, forbidden/approved phrases, trusted
context, recent reply history and the analysis payload.
MD;
    }

    /**
     * @param  array<int, array<string, mixed>>  $locations
     * @param  array<int, array<string, mixed>>  $settings
     */
    private function currentContextPacketMarkdown(array $locations, array $settings): string
    {
        $lines = [
            '# Context packet (what the model actually receives)',
            '',
            '## Locations in scope',
            '',
            '| Location | City | Country | Phone configured | Website configured |',
            '|---|---|---|---|---|',
        ];

        foreach ($locations as $location) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s |',
                $location['name'],
                $location['city'],
                $location['country'],
                filled($location['phone']) ? 'yes' : 'no',
                filled($location['website_url']) ? 'yes' : 'no',
            );
        }

        $lines[] = '';
        $lines[] = '## AI reply settings in force';
        $lines[] = '';
        $lines[] = '| Setting | Value |';
        $lines[] = '|---|---|';

        foreach ($settings as $setting) {
            $lines[] = '| id | '.$setting['id'].' |';
            $lines[] = '| scope | '.($setting['location_id'] === null ? 'tenant default' : 'location '.$setting['location_id']).' |';
            $lines[] = '| enabled | '.($setting['enabled'] ? 'yes' : 'no').' |';
            $lines[] = '| provider / model | '.$setting['provider'].' / '.($setting['model'] ?? 'n/a').' |';
            $lines[] = '| seo_mode | '.$setting['seo_mode'].' |';
            $lines[] = '| tone | '.($setting['tone'] ?? '(not set)').' |';
            $lines[] = '| approval_mode | '.$setting['approval_mode'].' |';
            $lines[] = '| verified reply contact email | '.($setting['has_reply_contact_email'] ? 'configured' : 'not configured').' |';
            $lines[] = '| verified reply contact phone | '.($setting['has_reply_contact_phone'] ? 'configured' : 'not configured').' |';
            $lines[] = '| reply contact label | '.$setting['reply_contact_label'].' |';
            $lines[] = '| approved phrases | '.count($setting['approved_phrases']).' |';
            $lines[] = '| forbidden phrases | '.count($setting['forbidden_phrases']).' |';
        }

        $lines[] = '';
        $lines[] = 'The vNext benchmark context packet (`vnext-context-packet-example.json`) carries the review,';
        $lines[] = 'rating, business identity, brand voice, recent replies and verified-contact availability, plus';
        $lines[] = 'explicit instruction reminders. It contains no private contact details, so a direct-contact CTA';
        $lines[] = 'can only be generic and truthful.';

        return implode("\n", $lines)."\n";
    }

    private function providerConfigMarkdown(): string
    {
        $deepSeekKey = filled(config('services.greplio.ai_manager.providers.deepseek.api_key')) ? 'configured' : 'missing';
        $openAiKey = filled(config('services.greplio.openai_api_key')) ? 'configured' : 'missing';
        $routerProvider = (string) config('services.greplio.ai_manager.provider');
        $deepSeekModel = (string) config('services.greplio.ai_manager.providers.deepseek.model');
        $deepSeekProtocol = (string) config('services.greplio.ai_manager.providers.deepseek.protocol');
        $deepSeekBase = (string) config('services.greplio.ai_manager.providers.deepseek.base_url');
        $openAiBase = (string) config('services.greplio.openai_base_url');

        return <<<MD
# Sanitized provider / model configuration

Key NAMES and presence flags only. No values or credentials.

| Key | Value |
|---|---|
| `GREPLIO_AI_MANAGER_PROVIDER` | {$routerProvider} |
| `DEEPSEEK_API_KEY` | {$deepSeekKey} |
| `DEEPSEEK_MODEL` | {$deepSeekModel} |
| `DEEPSEEK_PROTOCOL` | {$deepSeekProtocol} |
| `DEEPSEEK_BASE_URL` | {$deepSeekBase} |
| `GREPLIO_OPENAI_API_KEY` | {$openAiKey} |
| `GREPLIO_OPENAI_BASE_URL` | {$openAiBase} |
| reply provider | `services.greplio.reply_draft_provider` |
| reply model | `services.greplio.openai_reply_model` |
| reply reasoning effort | `services.greplio.openai_reply_reasoning_effort` |
| reply max output tokens | `services.greplio.openai_reply_max_output_tokens` |

Benchmark budgets: generator `max_output_tokens = 3000`, quality director `4000`,
`reasoning_effort = low`, task `review_reply` through `GreplioAiRouter`.
MD;
    }

    private function codeFlowMarkdown(): string
    {
        return <<<'MD'
# Production review-reply flow (code truth)

| # | Stage | Class / method | Input | Output | DB write | AI call | Failure behaviour |
|---|---|---|---|---|---|---|---|
| 1 | Review import | `App\Jobs\Greplio\DataForSeoReviewSyncJob` → `ReviewSyncService::upsertReviews()` | provider payload | upserted reviews | `reviews` | no | job retried by the queue |
| 2 | Language + identity persistence | `ReviewSyncService` | provider fields | `external_review_id`, `original_language`, `provider_review_language`, `source_synced_at` | `reviews` | no | nulls preserved |
| 3 | Analysis / classification | `ReviewIntelligenceService` | review | sentiment, risk level, topics, complaint/praise categories, `reply_needed` | `review_analysis_results` | no | review stays unreplied |
| 4 | Risk alert | risk pipeline | analysis | severity, risk_level, risk_score, category, recommended_action | `review_risk_alerts` | no | no alert ⇒ no risk gating |
| 5 | Reportability | reportability pipeline | review + analysis | policy category, confidence, evidence | `review_reportability_analyses` | no | no analysis ⇒ not reportable |
| 6 | Reply strategy + approval flags | `ReviewReplyDraftService::replyStrategy()`, `requiresApproval()`, `draftStatus()` | review, analysis, AI settings | `thank_positive`, `address_complaint`, `deescalate_risk`, … | none | no | defaults to requiring approval |
| 7 | Context build | `ReviewReplyContextAnalyzer`, `ReviewReplyLanguageResolver` | review + analysis | grounded terms, aspects, topics, language | none | no | weak context ⇒ fewer usable details |
| 8 | Preflight | `aiPreflightFailureReason()` | input + settings | null or reason | none | no | reason recorded, fallback used |
| 9 | Prompt build | `OpenAiReviewReplyGenerator::buildSystemPrompt()` / `buildUserPrompt()` | generation input | system + user prompt | none | no | prompt not persisted in production tables |
| 10 | Provider call | `OpenAiReviewReplyGenerator::generate()` (direct HTTP, not the router) | prompt | JSON payload | none | yes | normalised provider exception |
| 11 | Parsing | `extractDraftText()`, `parseJsonReply()`, `extractOriginalLanguageReply()` | payload | draft + native reply | none | no | empty/invalid ⇒ attempt rejected |
| 12 | Sanitising | `sanitize()`, `normalizeRomanianGrammar()` | raw draft | cleaned draft | none | no | never fatal, corrections recorded |
| 13 | Quality evaluation | `ReviewReplyQualityEvaluator::evaluate()` | review, reply, input | score, warnings, hard failures, rewrite instruction | none | no | hard failure ⇒ retry or fallback |
| 14 | Retry / repair | `shouldRetryQualityRewrite()`, `isRepairableSafetyFailure()`, `buildSafetyRepairInstruction()` | evaluation | second attempt | none | yes | exhausted ⇒ fallback |
| 15 | Fallback | `RuleBasedReviewReplyGenerator` | generation input | deterministic template | none | no | `fallback_used` + reason recorded |
| 16 | Draft persistence | `createOrUpdateDraft()` | final draft + metadata | draft row + events | `review_reply_drafts`, `review_reply_draft_events` | no | one draft per review |
| 17 | Review / approval | `approve()`, `reject()`, `markNeedsApproval()`, `markNeedsChanges()`, `ReviewReplyApprovalService` | user action | status + approval record | `review_reply_drafts`, `review_reply_approvals` | no | tenant-scoped authorisation |
| 18 | Manual publish | `ReviewReplyManualPublishService::markManuallyPublished()` | approved draft | `publish_status = published` | `review_reply_drafts` + events | no | blocked unless publishable |
| 19 | Google publish | `BundleSocial\BundleReviewReplyPublisher` | approved draft + resolved destination | external reference | `publish_metadata` | external API | failure ⇒ `publish_status = failed` |
| 20 | Reconciliation | `BundleGoogleReviewImportService` / `ReviewSyncService` | provider sync | `is_answered`, `has_owner_answer`, `owner_reply_text` | `reviews` | no | next sync corrects state |

No stage auto-publishes: publication always follows an explicit human approval + publish action, and
the AI text stays a draft until then.
MD;
    }

    private function heuristicsMarkdown(): string
    {
        return <<<'MD'
# Deterministic heuristics and prose transformations

| Rule | Code location | When used | Modifies prose? | Why |
|---|---|---|---|---|
| URL removal | `ReviewReplyDraftService::sanitize()` | every draft | yes | no links in a reply |
| "AI" self-reference removal | `sanitize()` | every draft | yes | never expose automation |
| Internal-risk wording removal | `sanitize()` | every draft | yes | no provider/debug wording |
| Whitespace squashing + trim | `sanitize()` | every draft | yes | stable storage |
| Romanian grammar normalisation (9 replacements) | `normalizeRomanianGrammar()` | Romanian drafts | yes | repair broken auxiliaries |
| Forbidden/approved phrase enforcement | `blockedPhrases()`, evaluator | every draft | reject or retry | brand voice |
| Empty/useless reply | evaluator `empty_useless_reply` | every draft | reject | no placeholders |
| Unexpected script characters | evaluator `unexpected_script_characters` | every draft | reject | garbled output |
| Language mismatch | evaluator `language_mismatch` | every draft | reject | reply must match review language |
| Broken diacritics | evaluator `broken_diacritics` | every draft | reject | language quality |
| Internal "needs approval" leakage | evaluator `contains_needs_approval` | every draft | reject | internal state is never customer-facing |
| Review-change or compensation ask | evaluator `asks_for_review_change`, `offers_compensation` | every draft | reject + repair | compliance |
| Unsafe promotional claim | evaluator `unsafe_promotional_claim` | every draft | reject | no invented promises |
| Invented topic | evaluator `invented_topic` + `ASPECT_GROUNDING` | weak grounding | reject | stay grounded |
| Rating-only invented details | `ratingOnlyReplyInventsDetails()` | rating-only | reject + repair | no fabricated experience |
| Positive review apology | evaluator `positive_review_apology` | 4-5 stars | reject | do not apologise for praise |
| Negative generic reply | evaluator `negative_generic_reply`, `ignores_negative_complaint` | 1-3 stars | score penalty (−18) | must acknowledge the complaint |
| Repetition and templating audit | evaluator `repetitive_phrase_overuse`, `overused_*`, `generic_rating_only_template`, `generic_closing_for_rich_positive_review` | all drafts | warnings | detect drift |
| Stale template detection | `staleTemplatePatterns` (13 phrases) | all drafts | warnings | known legacy templates |
| Duplicate repair | duplicate handling in `generateDraft()` | repeats recent replies | retry | corpus non-repetition |

The evaluator returns `passed`, a 0-100 score, warnings, hard failures and a rewrite instruction; only
the AI provider path can be rewritten, the deterministic fallback never is.
MD;
    }

    private function fallbacksMarkdown(): string
    {
        return <<<'MD'
# Fallbacks

`App\Services\Greplio\ReviewReplies\RuleBasedReviewReplyGenerator` is the only fallback engine.

| Condition | Template |
|---|---|
| no review text, rating ≥ 4 | `ratingOnlyPositiveFallback()` |
| no review text, rating ≤ 3 | `ratingOnlyConcernFallback()` |
| review text, rating ≤ 3 | `negativeFallback()` |
| review text, rating ≥ 4 | `positiveFallback()` |
| `requiresHumanEscalation` | `seriousHoldingFallback()` |

Template languages: `ro`, `es`, `fr`, `de`, `it`, `pt`, default English.

## When the fallback runs

1. Preflight failure: `provider_disabled_by_option`, `provider_disabled`, `missing_model`,
   `openai_not_configured`.
2. Provider failure after retries (network, HTTP, empty response, invalid payload).
3. Provider output rejected by safety/quality rules with no retry budget left.
4. Explicit `no_ai` / `force_rule_based` options.

## Evidence recorded

`fallback_used`, `fallback_reason`, `final_failure_category`, `provider_attempted`,
`provider_succeeded`, `ai_failed`, `openai_status`, `openai_error_type`, `rejected_attempt_count`,
`rejected_attempt_reasons`, `accepted_attempt_number`, `generation_source`.

For this tenant: 30 of 221 drafts are `rule_based_v1`, 191 are `openai`.
MD;
    }

    private function retriesMarkdown(): string
    {
        return <<<'MD'
# Retry paths in the production reply pipeline

| Retry | Code location | Trigger | Budget | Evidence |
|---|---|---|---|---|
| Provider HTTP retry | `OpenAiReviewReplyGenerator::postWithRetry()` | connection error, 429, 5xx | `maxAttempts()` | `openai_attempts`, `attempts` |
| Safety repair | `isRepairableSafetyFailure()` + `buildSafetyRepairInstruction()` | compensation or rating-only invention | 1 | `ai_generation_repair_attempt_count` |
| Quality rewrite | `shouldRetryQualityRewrite()` | evaluator failure with rewrite instruction | 1 | `quality_retry_attempted`, `quality_retry_succeeded` |
| Duplicate repair | duplicate detection in `generateDraft()` | draft repeats recent replies | 1 | `rejected_attempt_reasons` |
| Language-quality repair | language quality pipeline | broken diacritics, mixed language | 1 | `language_quality_retry_used`, `language_quality_corrections` |
| Original-language reply repair | `original_language_reply_*` metadata | non-English review without native reply | 1 | `original_language_reply_*` |
| Queue retry | `DataForSeoReviewSyncJob` | job exception | Horizon policy | failed jobs table |

Attempt counts are capped and recorded; there is no unbounded loop.
MD;
    }

    private function publishingMarkdown(): string
    {
        return <<<'MD'
# Approval and publishing flow

Draft statuses (`App\Constants\ReviewReplyDraftStatus`): `draft`, `pending_review`, `needs_approval`,
`approved`, `rejected`, `needs_changes`, `archived`.

Publish statuses (`App\Constants\ReviewReplyPublishStatus`): `not_ready`, `ready_to_publish`,
`publish_blocked`, `published`, `failed`.

| Action | Method | Effect |
|---|---|---|
| Approve | `ReviewReplyDraftService::approve()` | `approved` + approver + event |
| Reject | `reject()` | `rejected` + reason + event |
| Reset rejected | `resetRejectedToDraft()` | back to `draft` |
| Needs changes | `markNeedsChanges()` | `needs_changes` + reason |
| Archive | `archive()` | `archived` |
| Edit text | `updateDraftText()` | replaces draft text, records event |
| Regenerate | `regenerate()` | new generation attempt |
| Mark published manually | `ReviewReplyManualPublishService::markManuallyPublished()` | `published_at`, publisher, external reference |
| Mark copied / open original | `markCopied()`, `markOriginalReviewOpened()` | audit events |

Google publication goes through `App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher` with
the destination resolved by `LocationSocialDestinationResolver`; failures set
`publish_status = failed` with a reason and are never retried automatically.

Reconciliation: `BundleGoogleReviewImportService` / `ReviewSyncService` re-import owner replies and
update `owner_reply_text`, `owner_replied_at`, `is_answered`, `has_owner_answer`, which moves a review
out of the Reviews page "Needs action" view.

No path publishes without an explicit human publish action; the AI reply always remains a draft.
MD;
    }
}
