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
    ) {}

    /**
     * @return array{passed: bool, score: int, reasons: array<int, string>, rewrite_instruction: ?string}
     */
    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'score' => $this->score,
            'reasons' => $this->reasons,
            'rewrite_instruction' => $this->rewriteInstruction,
        ];
    }
}
