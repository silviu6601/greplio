<?php

namespace App\Services\Greplio\Ai\Providers;

/**
 * DeepSeek text/reasoning adapter for the shared Greplio AI router.
 *
 * DEV default text provider (DeepSeek Flash). Uses the configured
 * DeepSeek OpenAI-compatible endpoint and maps the configured protocol
 * (DEEPSEEK_PROTOCOL, default responses) to /responses or /chat/completions.
 * Image generation is intentionally NOT routed here; Greplio keeps the
 * existing OpenAI image pipeline.
 */
class DeepSeekTextProvider extends AbstractOpenAiCompatibleTextProvider
{
    public function providerSlug(): string
    {
        return 'deepseek';
    }

    protected function baseUrl(): string
    {
        return (string) config('services.greplio.ai_manager.providers.deepseek.base_url', 'https://api.deepseek.com');
    }

    protected function apiKey(): string
    {
        return (string) config('services.greplio.ai_manager.providers.deepseek.api_key');
    }

    protected function model(): string
    {
        // The model name is a single source of truth in configuration
        // (DEEPSEEK_MODEL → services.greplio.ai_manager.providers.deepseek.model);
        // no model name is hardcoded in application code.
        return (string) config('services.greplio.ai_manager.providers.deepseek.model');
    }

    /**
     * Step 40A.2 — DeepSeek chat-completions accepts JSON-object mode only, not
     * native json_schema; the shared provider adds the schema instruction and
     * validates the response locally.
     */
    protected function supportsNativeJsonSchema(): bool
    {
        return false;
    }

    protected function protocol(): string
    {
        return (string) config('services.greplio.ai_manager.providers.deepseek.protocol', self::PROTOCOL_RESPONSES);
    }
}
