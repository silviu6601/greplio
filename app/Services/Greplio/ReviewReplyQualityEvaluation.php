<?php

namespace App\Services\Greplio;

readonly class ReviewReplyQualityEvaluation
{
    /**
     * @param  array<int, string>  $reasons
     */
    public function __construct(
        public bool $passed,
        public int $score,
        public array $reasons,
        public ?string $rewriteInstruction,
        public ?string $languageDetected = null,
        public ?string $languageExpected = null,
        public array $groundedTermsUsed = [],
        public array $unsupportedTermsFound = [],
        public array $hardFailureReasons = [],
    ) {}

    /** @return array<int, string> */
    public function warnings(): array
    {
        return array_values(array_diff($this->reasons, $this->hardFailureReasons));
    }

    /** @return array<int, string> */
    public function hardFailures(): array
    {
        return $this->hardFailureReasons;
    }

    /**
     * @return array{passed: bool, score: int, reasons: array<int, string>, rewrite_instruction: ?string, language_detected: ?string, language_expected: ?string, grounded_terms_used: array<int, string>, unsupported_terms_found: array<int, string>}
     */
    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'score' => $this->score,
            'reasons' => $this->reasons,
            'rewrite_instruction' => $this->rewriteInstruction,
            'language_detected' => $this->languageDetected,
            'language_expected' => $this->languageExpected,
            'grounded_terms_used' => $this->groundedTermsUsed,
            'unsupported_terms_found' => $this->unsupportedTermsFound,
        ];
    }
}
