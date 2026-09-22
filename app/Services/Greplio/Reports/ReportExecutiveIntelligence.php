<?php

namespace App\Services\Greplio\Reports;

use App\Constants\GreplioAiTask;
use App\Models\ReportExecutiveSummary;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 33A — Report Executive Intelligence (SHADOW).
 *
 * The deterministic truth packet is the only input; the model may summarize,
 * prioritize and compress, but never create metrics, invent events, or claim
 * causation. Unchanged truth + period + scope + prompt/playbook reuse the
 * stored summary with zero AI calls, and a provider failure keeps the last
 * good summary while the deterministic report stays fully useful.
 */
class ReportExecutiveIntelligence
{
    public const PROMPT_VERSION = 'report-executive-intelligence:v1';

    public const PLAYBOOK_VERSION = 'report-executive-playbook:v1';

    /** @var array<int, string> */
    public const SUMMARY_KEYS = [
        'executive_summary',
        'attention_priority',
        'positive_change',
        'negative_change',
        'outcome_summary',
        'next_period_focus',
    ];

    /** @var array<int, string> */
    public const PROHIBITED_COPY = [
        'caused by', 'thanks to greplio', 'guaranteed', 'guarantee',
        'will increase your rating', 'ranking improvement', 'rank higher',
        'top of google', 'proven to', 'roi of', '5 star', '5-star',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    public static function systemPrompt(string $language = 'English'): string
    {
        return <<<PROMPT
You are the executive report writer for Greplio, a multi-location Google review and reputation service.

You receive ONE deterministic truth packet. It contains the only facts you may use: verified profile metrics, review activity, recurring customer issues, what Greplio prepared or published, what needs the customer, and conservative observed comparisons.

Rules:
- Never invent numbers, events, locations, campaigns, dates or outcomes.
- Never claim or imply that Greplio caused an outcome. Describe what was observed between periods only.
- Never mention rankings, SEO movement, ratings guarantees, incentives or review gating.
- Never include customer names, emails, phone numbers or review text.
- Executive summary: at most 3 short statements an owner can scan in under 30 seconds.
- attention_priority: real actionable items only, taken from needs_you.
- positive_change / negative_change: observed comparisons with their baseline.
- outcome_summary: conservative; say plainly when it is too early to judge.
- next_period_focus: what Greplio will monitor or recheck next.
- Write in {$language}. Keep every line short, factual and business-friendly.

Answer with the structured object only.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        $lines = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => self::SUMMARY_KEYS,
            'properties' => array_fill_keys(self::SUMMARY_KEYS, $lines),
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function summarize(Tenant $tenant, array $packet, array $options = []): array
    {
        $fingerprint = $this->fingerprint($packet);
        $scopeKey = (string) ($packet['scope']['location_count'] === 1
            ? 'location_'.($packet['scope']['location_ids'][0] ?? 'unknown')
            : 'all_locations');
        $periodKey = (string) $packet['period']['type'].':'.$packet['period']['start'].':'.$packet['period']['end'];

        $stored = $this->storedFor($tenant, $periodKey, $scopeKey);
        $refresh = (bool) ($options['refresh'] ?? false);

        if (! $refresh && $stored !== null && $this->isCurrent($stored, $fingerprint)) {
            return $this->result($stored->status === ReportExecutiveSummary::STATUS_FAILED ? ReportExecutiveSummary::STATUS_FAILED : ReportExecutiveSummary::STATUS_REUSED, 0, (array) $stored->payload, $stored, $tenant, $periodKey, $scopeKey, $fingerprint, $packet);
        }

        try {
            $aiResult = $this->router->run(
                GreplioAiTask::REPORT_EXECUTIVE_INTELLIGENCE,
                [
                    'messages' => [
                        ['role' => 'system', 'content' => self::systemPrompt()],
                        ['role' => 'user', 'content' => (string) json_encode($this->promptPayload($packet), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'report_executive_summary',
                    'schema' => self::responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.report_executive_intelligence.max_output_tokens', 6000),
                ],
            );
        } catch (GreplioAiException $exception) {
            return $this->failure($tenant, $packet, $periodKey, $scopeKey, $fingerprint, 'provider_'.$exception->errorCategory, $stored);
        } catch (Throwable) {
            return $this->failure($tenant, $packet, $periodKey, $scopeKey, $fingerprint, 'unknown', $stored);
        }

        $structured = is_array($aiResult->structured) ? $aiResult->structured : $this->decode($aiResult->content);
        $validation = $this->validate($packet, $structured);

        if (! $validation['ok']) {
            Log::warning('greplio.reports.executive_validation_failed', [
                'tenant_id' => $tenant->getKey(),
                'period' => $periodKey,
                'errors' => $validation['errors'],
            ]);

            return $this->failure($tenant, $packet, $periodKey, $scopeKey, $fingerprint, 'validation_'.implode(',', array_slice($validation['errors'], 0, 4)), $stored, $aiResult);
        }

        $this->persist($tenant, $packet, $periodKey, $scopeKey, $fingerprint, $validation['output'], ReportExecutiveSummary::STATUS_OK, null, $aiResult);

        return $this->result(ReportExecutiveSummary::STATUS_OK, 1, $validation['output'], null, $tenant, $periodKey, $scopeKey, $fingerprint, $packet, $aiResult);
    }

    /**
     * Cached database read: safe on a report render, zero AI calls.
     *
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>|null
     */
    public function currentSummary(Tenant $tenant, array $packet): ?array
    {
        $scopeKey = (string) ($packet['scope']['location_count'] === 1
            ? 'location_'.($packet['scope']['location_ids'][0] ?? 'unknown')
            : 'all_locations');
        $periodKey = (string) $packet['period']['type'].':'.$packet['period']['start'].':'.$packet['period']['end'];

        $stored = $this->storedFor($tenant, $periodKey, $scopeKey);

        return $stored !== null && $this->isCurrent($stored, $this->fingerprint($packet)) && is_array($stored->payload)
            ? $stored->payload
            : null;
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    public function fingerprint(array $packet): string
    {
        return hash('sha256', (string) json_encode([
            self::PROMPT_VERSION,
            self::PLAYBOOK_VERSION,
            $packet['contract'] ?? null,
            $packet['period'],
            $packet['scope'],
            $packet['facts'],
            $packet['greplio_work'],
            $packet['outcomes'],
            $packet['needs_you'],
            $packet['repeated_issues'],
            $packet['locations'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $output
     * @return array{ok: bool, errors: array<int, string>, output: array<string, mixed>}
     */
    public function validate(array $packet, array $output): array
    {
        $errors = [];
        $clean = [];

        foreach (self::SUMMARY_KEYS as $key) {
            $value = $output[$key] ?? [];

            if (! is_array($value)) {
                $errors[] = "invalid_{$key}";
                $clean[$key] = [];

                continue;
            }

            $lines = array_values(array_filter(array_map(
                fn ($line): string => is_string($line) ? trim($line) : '',
                $value,
            ), fn (string $line): bool => $line !== ''));

            if ($key === 'executive_summary') {
                $limit = (int) config('services.greplio.reports.executive.max_summary_statements', 3);
                $lines = array_slice($lines, 0, $limit);
            }

            $clean[$key] = $lines;
        }

        if ($clean['executive_summary'] === []) {
            $errors[] = 'missing_executive_summary';
        }

        $haystack = strtolower(implode(' ', array_merge(...array_values($clean))));

        /*
         * Step 33A — the guard targets affirmative claims. A sentence that
         * correctly states Greplio does *not* ask for 5-star reviews, or makes
         * *no* ranking claims, is exactly the language we want, so negations
         * are allowed through.
         */
        $offendingPhrase = $this->affirmativeProhibitedPhrase($haystack);

        if ($offendingPhrase !== null) {
            $position = strpos($haystack, $offendingPhrase) ?: 0;
            $snippet = trim((string) substr($haystack, max(0, $position - 60), 140));
            $errors[] = 'prohibited_wording:'.$offendingPhrase.' — '.$snippet;
        }

        if (str_contains($haystack, '@')) {
            $errors[] = 'output_contains_customer_identifiers';
        }

        /*
         * Invented-number guard: a number in the summary must either exist in
         * the truth packet or be an unambiguous non-metric number (a day up to
         * 31, the 30/60/90 verification windows, or a year).
         */
        $allowedNumbers = $this->packetNumbers($packet);
        preg_match_all('/\b(\d+(?:\.\d+)?)\b/', $haystack, $matches);

        foreach (array_values(array_unique((array) ($matches[1] ?? []))) as $number) {
            $numeric = (float) $number;
            $allowedByConvention = $numeric <= 31
                || in_array($numeric, [60.0, 90.0], true)
                || ($numeric >= 2000 && $numeric <= 2100);

            if (! $allowedByConvention && ! in_array((string) $number, $allowedNumbers, true)) {
                $errors[] = 'invented_number:'.$number;
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'output' => $clean];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<int, string>
     */
    private function packetNumbers(array $packet): array
    {
        $numbers = [];

        array_walk_recursive($packet, function ($value) use (&$numbers): void {
            if (is_int($value) || is_float($value)) {
                $numbers[] = (string) $value;
                $numbers[] = (string) (float) $value;
            }
        });

        foreach ($packet['period'] as $value) {
            if (is_string($value) && preg_match_all('/\d+/', $value, $m)) {
                foreach ($m[0] as $number) {
                    $numbers[] = (string) (int) $number;
                }
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function promptPayload(array $packet): array
    {
        return [
            'task' => 'report_executive_intelligence',
            'period' => $packet['period'],
            'scope' => $packet['scope'],
            'reviews' => $packet['reviews'],
            'profile' => $packet['profile'],
            'greplio_work' => $packet['greplio_work'],
            'outcomes' => $packet['outcomes'],
            'needs_you' => $packet['needs_you'],
            'repeated_issues' => $packet['repeated_issues'],
            'locations' => $packet['locations'],
            'facts' => $packet['facts'],
            'next_steps' => $packet['next_steps'],
            'provenance' => $packet['provenance'],
        ];
    }

    private function storedFor(Tenant $tenant, string $periodKey, string $scopeKey): ?ReportExecutiveSummary
    {
        return ReportExecutiveSummary::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('period_key', $periodKey)
            ->where('scope_key', $scopeKey)
            ->first();
    }

    private function isCurrent(ReportExecutiveSummary $stored, string $fingerprint): bool
    {
        return $stored->truth_fingerprint === $fingerprint && $stored->prompt_version === self::PROMPT_VERSION;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $payload
     */
    private function persist(
        Tenant $tenant,
        array $packet,
        string $periodKey,
        string $scopeKey,
        string $fingerprint,
        array $payload,
        string $status,
        ?string $failureReason = null,
        ?GreplioAiResult $aiResult = null,
    ): void {
        ReportExecutiveSummary::query()->updateOrCreate(
            ['tenant_id' => $tenant->getKey(), 'period_key' => $periodKey, 'scope_key' => $scopeKey],
            [
                'period_type' => (string) $packet['period']['type'],
                'period_start' => $packet['period']['start'],
                'period_end' => $packet['period']['end'],
                'location_ids' => $packet['scope']['location_ids'],
                'prompt_version' => self::PROMPT_VERSION,
                'playbook_version' => self::PLAYBOOK_VERSION,
                'truth_fingerprint' => $fingerprint,
                'status' => $status,
                'summary' => implode(' ', (array) ($payload['executive_summary'] ?? [])),
                'payload' => $payload,
                'provider' => $aiResult?->provider,
                'model' => $aiResult?->model,
                'input_tokens' => $aiResult?->inputTokens,
                'output_tokens' => $aiResult?->outputTokens,
                'reasoning_tokens' => $aiResult?->reasoningTokens,
                'latency_ms' => $aiResult?->latencyMs,
                'request_id' => $aiResult?->requestId,
                'failure_reason' => $failureReason,
                'generated_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    private function failure(
        Tenant $tenant,
        array $packet,
        string $periodKey,
        string $scopeKey,
        string $fingerprint,
        string $reason,
        ?ReportExecutiveSummary $stored,
        ?GreplioAiResult $aiResult = null,
    ): array {
        /*
         * Last-good behaviour: a provider/validation failure never erases a
         * usable summary, and the deterministic report stays fully useful.
         */
        $payload = $stored !== null && is_array($stored->payload) && $stored->status !== ReportExecutiveSummary::STATUS_FAILED
            ? (array) $stored->payload
            : null;

        if ($payload !== null) {
            return $this->result(ReportExecutiveSummary::STATUS_FAILED, 1, $payload, $stored, $tenant, $periodKey, $scopeKey, $fingerprint, $packet, $aiResult);
        }

        $this->persist($tenant, $packet, $periodKey, $scopeKey, $fingerprint, [], ReportExecutiveSummary::STATUS_FAILED, $reason, $aiResult);

        return [
            'status' => ReportExecutiveSummary::STATUS_FAILED,
            'ai_calls' => 1,
            'payload' => null,
            'errors' => [$reason],
            'usage' => $this->usage($aiResult),
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function result(
        string $status,
        int $aiCalls,
        ?array $payload,
        ?ReportExecutiveSummary $stored,
        Tenant $tenant,
        string $periodKey,
        string $scopeKey,
        string $fingerprint,
        array $packet,
        ?GreplioAiResult $aiResult = null,
    ): array {
        return [
            'status' => $status,
            'ai_calls' => $aiCalls,
            'period_key' => $periodKey,
            'scope_key' => $scopeKey,
            'fingerprint' => $fingerprint,
            'payload' => $payload,
            'usage' => $this->usage($aiResult ?? null) ?? [
                'provider' => $stored?->provider,
                'model' => $stored?->model,
                'input_tokens' => $stored?->input_tokens,
                'output_tokens' => $stored?->output_tokens,
                'reasoning_tokens' => $stored?->reasoning_tokens,
                'latency_ms' => $stored?->latency_ms,
                'request_id' => $stored?->request_id,
            ],
            'tenant_id' => (int) $tenant->getKey(),
            'period' => $packet['period'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function usage(?GreplioAiResult $result): ?array
    {
        if ($result === null) {
            return null;
        }

        return [
            'provider' => $result->provider,
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'latency_ms' => $result->latencyMs,
            'request_id' => $result->requestId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $content): array
    {
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Returns the first prohibited phrase used affirmatively, or null.
     */
    public function affirmativeProhibitedPhrase(string $haystack): ?string
    {
        $negationCues = ['no ', 'not ', 'never ', 'without ', 'avoid ', 'avoids ', 'instead of ', 'rather than '];

        foreach (self::PROHIBITED_COPY as $phrase) {
            $offset = 0;

            while (($position = strpos($haystack, $phrase, $offset)) !== false) {
                $window = substr($haystack, max(0, $position - 40), $position - max(0, $position - 40));
                $negated = false;

                foreach ($negationCues as $cue) {
                    if (str_contains($window, $cue)) {
                        $negated = true;

                        break;
                    }
                }

                if (! $negated) {
                    return $phrase;
                }

                $offset = $position + strlen($phrase);
            }
        }

        return null;
    }
}
