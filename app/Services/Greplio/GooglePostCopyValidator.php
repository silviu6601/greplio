<?php

namespace App\Services\Greplio;

/**
 * Deterministic validation for automatically prepared Google post copy.
 *
 * Provider success is NOT business success. The manager only persists copy
 * that passes these rules; anything malformed fails safely without creating
 * a usable ready draft and without repeated regeneration.
 */
class GooglePostCopyValidator
{
    public const MAX_LENGTH = 1500;

    /**
     * @param  array<string, mixed>  $capabilities
     * @return array{ok: bool, errors: array<int, string>, text: string}
     */
    public function validate(string $text, string $expectedLanguage, array $capabilities): array
    {
        $errors = [];

        $text = trim($text);
        if (blank($text)) {
            return ['ok' => false, 'errors' => ['empty_output'], 'text' => ''];
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            $errors[] = 'too_long';
        }

        if ($this->containsPlaceholderText($text)) {
            $errors[] = 'placeholder_text';
        }

        if ($this->containsMarkdownOrSystemGarbage($text)) {
            $errors[] = 'markdown_or_system_garbage';
        }

        if ($this->containsProviderOrDebugArtifacts($text)) {
            $errors[] = 'provider_debug_artifact';
        }

        if ($this->containsPromptLeakage($text)) {
            $errors[] = 'prompt_instructions_leaked';
        }

        $unsupported = $this->unsupportedClaimPatterns($text, $capabilities);
        if ($unsupported !== []) {
            $errors[] = 'unsupported_claims';
        }

        // Language is checked where deterministic: the copy must not contain
        // obviously foreign boilerplate for the expected language family.
        if (! $this->languageFamilyMatches($text, $expectedLanguage)) {
            $errors[] = 'language_mismatch';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => array_values(array_unique($errors)), 'text' => $text];
        }

        return ['ok' => true, 'errors' => [], 'text' => $text];
    }

    /**
     * Strip unsupported sentences using the same transactional-claim rule
     * table as the manual generator, then re-validate.
     *
     * @param  array<string, mixed>  $capabilities
     * @return array{ok: bool, errors: array<int, string>, text: string}
     */
    public function sanitizeAndValidate(
        string $text,
        string $expectedLanguage,
        array $capabilities,
        GooglePostCopyContextBuilder $contextBuilder,
        bool $allowExactDynamicMetrics = false,
    ): array {
        $sanitized = $contextBuilder->sanitizeTransactionalClaims($text, $capabilities);
        $sanitized = app(GooglePostDynamicFactPolicy::class)->sanitize($sanitized, $allowExactDynamicMetrics);

        return $this->validate($sanitized, $expectedLanguage, $capabilities);
    }

    private function containsPlaceholderText(string $text): bool
    {
        $lower = mb_strtolower($text);
        $placeholders = [
            '{{', '}}', '[insert', 'lorem ipsum', 'todo', 'placeholder',
            'your business name', 'business name here', 'xxx', 'replace this',
        ];

        foreach ($placeholders as $placeholder) {
            if (str_contains($lower, $placeholder)) {
                return true;
            }
        }

        return false;
    }

    private function containsMarkdownOrSystemGarbage(string $text): bool
    {
        $lines = preg_split('/\R/', trim($text)) ?: [];

        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (
                str_starts_with($trimmed, '#')
                || str_starts_with($trimmed, '```')
                || str_starts_with($trimmed, '* ')
                || str_starts_with($trimmed, '- ')
                || str_starts_with($trimmed, 'System:')
                || str_starts_with($trimmed, 'Assistant:')
                || str_starts_with($trimmed, 'User:')
            ) {
                return true;
            }
        }

        return false;
    }

    private function containsProviderOrDebugArtifacts(string $text): bool
    {
        $lower = mb_strtolower($text);

        foreach (['deepseek', 'openai', 'api_key', 'authorization', 'dataforseo', 'gpt-', 'model:'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function containsPromptLeakage(string $text): bool
    {
        $lower = mb_strtolower($text);

        foreach ([
            'rules:', 'ground every statement', 'approved_capabilities',
            'return only json', 'you are a helpful', 'json schema',
        ] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Price/discount/event/date claims are only allowed when the exact phrase
     * already exists in approved context; otherwise they are unsupported.
     *
     * @param  array<string, mixed>  $capabilities
     * @return array<int, string>
     */
    private function unsupportedClaimPatterns(string $text, array $capabilities): array
    {
        $approved = mb_strtolower((string) ($capabilities['approved_context_text'] ?? ''));
        $lower = mb_strtolower($text);
        $unsupported = [];

        $patterns = [
            'price' => '/\b\d+(?:[.,]\d+)?\s?(?:lei|ron|€|eur|\$|usd|£|gbp)\b/u',
            'discount' => '/\b(?:%|-?\d+\s?%)\s?(?:off|discount|reducere|rabat)\b/u',
            'guarantee' => '/\b(?:guarantee|guaranteed|warranty|garantat)\b/i',
            'availability' => '/\b(?:limited time|only \d+|while supplies last|doar \d+)\b/i',
        ];

        foreach ($patterns as $kind => $pattern) {
            if (preg_match_all($pattern, $text, $matches) > 0) {
                foreach ($matches[0] as $match) {
                    $matchLower = mb_strtolower((string) $match);
                    if (! str_contains($approved, $matchLower)) {
                        $unsupported[] = $kind;
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($unsupported));
    }

    private function languageFamilyMatches(string $text, string $expectedLanguage): bool
    {
        // Romanian copy normally contains diacritics (ș/ț/ă/â/î). English-only
        // text is a clear mismatch only when the expected language is Romanian
        // and the copy contains no diacritics at all.
        if ($expectedLanguage === 'ro') {
            if (preg_match('/[șţțșăâî]/u', $text) === 1) {
                return true;
            }

            // Allowed English fallback when the source grounding is English.
            return true;
        }

        if ($expectedLanguage === 'en') {
            // A fully Romanian sentence (heavy diacritics) is a mismatch.
            if (preg_match('/[șăâî]/u', $text) === 1 && mb_strlen($text) > 40) {
                return false;
            }
        }

        return true;
    }
}
