<?php

namespace App\Services\Greplio\Ai\Contracts;

use App\Services\Greplio\Ai\GreplioAiResult;

/**
 * Text/reasoning AI provider adapter contract.
 *
 * Adapters own endpoint, authentication, protocol mapping, request format,
 * response normalization, usage, and provider errors. Business/managers only
 * ever see GreplioAiResult.
 */
interface GreplioAiTextProvider
{
    public function providerSlug(): string;

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     */
    public function run(string $task, array $input, array $options = []): GreplioAiResult;
}
