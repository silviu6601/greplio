<?php

namespace App\Services\ProfileOptimization;

use Illuminate\Support\Str;

class DescriptionPreparationService
{
    /**
     * Evaluate an existing description without assigning an arbitrary SEO
     * score. The returned status is a quality classification, not a ranking.
     *
     * @param  array<string, mixed>  $context
     * @return array{status: string, length: int, issues: array<int, string>}
     */
    public function assessQuality(string $description, array $context = []): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $description));
        $length = mb_strlen($text);
        $issues = [];

        if ($text === '') {
            return ['status' => 'missing', 'length' => 0, 'issues' => ['The description is empty.']];
        }

        if ($length > 750) {
            $issues[] = 'The description exceeds Google’s 750-character guidance.';
        }

        if ($length < 80) {
            $issues[] = 'The description is too short to communicate distinctive services or audience.';
        }

        if ($this->isGeneric($text)) {
            $issues[] = 'The description reads like a generic template and does not distinguish this business.';
        }

        if ($this->unsupportedClaim($text) !== null) {
            $issues[] = $this->unsupportedClaim($text);
        }

        if ($this->uppercaseRatio($text) > 0.45) {
            $issues[] = 'The description uses excessive capitalization, which reads as keyword spam.';
        }

        $status = match (true) {
            in_array('The description exceeds Google’s 750-character guidance.', $issues, true) => 'too_long',
            in_array('The description is empty.', $issues, true) => 'missing',
            $issues !== [] => 'weak',
            $this->coversBusiness($text, $context) => 'strong',
            default => 'acceptable',
        };

        return ['status' => $status, 'length' => $length, 'issues' => $issues];
    }

    /**
     * A meaningful semantic difference, not a simple string inequality.
     */
    public function semanticDifference(string $left, string $right): bool
    {
        $a = $this->tokens($left);
        $b = $this->tokens($right);

        if ($a === [] || $b === []) {
            return true;
        }

        $shared = count(array_intersect($a, $b));
        $overlap = $shared / max(1, min(count($a), count($b)));

        return $overlap < 0.7;
    }

    /**
     * @return array<int, string>
     */
    public function validatePrepared(string $description): array
    {
        $errors = [];
        $text = trim((string) preg_replace('/\s+/u', ' ', $description));
        $length = mb_strlen($text);

        if ($length < 1 || $length > 750) {
            $errors[] = 'The prepared description must be between 1 and 750 characters.';
        }

        if (preg_match('/https?:\/\/|www\./i', $text) === 1) {
            $errors[] = 'The prepared description must not contain website links.';
        }

        if ($this->unsupportedClaim($text) !== null) {
            $errors[] = $this->unsupportedClaim($text);
        }

        if ($this->uppercaseRatio($text) > 0.45) {
            $errors[] = 'The prepared description uses excessive capitalization.';
        }

        return $errors;
    }

    private function isGeneric(string $text): bool
    {
        $lower = mb_strtolower($text);

        return str_contains($lower, 'we are committed to')
            || str_contains($lower, 'we offer quality')
            || str_contains($lower, 'your one-stop')
            || str_contains($lower, 'best service')
            || str_contains($lower, 'family owned and operated since')
            || Str::wordCount($text) < 12;
    }

    private function unsupportedClaim(string $text): ?string
    {
        if (preg_match('/\b(guarantee(?:d|s)?|#\s*1|top[- ]rated|best in|cheapest|lowest prices?|award[- ]winning)\b/i', $text) === 1) {
            return 'The description contains an unsupported ranking, guarantee or superlative claim.';
        }

        return null;
    }

    private function uppercaseRatio(string $text): float
    {
        $letters = preg_replace('/[^A-Za-z]/u', '', $text) ?: '';

        if ($letters === '') {
            return 0.0;
        }

        $upper = preg_replace('/[^A-Z]/u', '', $letters) ?: '';

        return mb_strlen($upper) / max(1, mb_strlen($letters));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function coversBusiness(string $text, array $context): bool
    {
        $haystack = mb_strtolower($text);

        foreach (array_merge(
            [(string) ($context['business_name'] ?? '')],
            (array) ($context['services'] ?? []),
            [(string) ($context['category'] ?? '')],
        ) as $term) {
            $term = trim((string) $term);

            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $normalized = (string) preg_replace('/[^a-z0-9\s]/u', ' ', mb_strtolower($text));

        return collect(preg_split('/\s+/', $normalized) ?: [])
            ->map(fn (string $token): string => trim($token))
            ->filter(fn (string $token): bool => $token !== '' && mb_strlen($token) > 1)
            ->unique()
            ->values()
            ->all();
    }
}
