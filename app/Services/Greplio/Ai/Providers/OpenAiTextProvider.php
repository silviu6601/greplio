<?php

namespace App\Services\Greplio\Ai\Providers;

/**
 * OpenAI text adapter for the shared Greplio AI router.
 *
 * Production text provider for Greplio managers. Uses the existing Greplio
 * OpenAI configuration and the Responses protocol. The proven OpenAI image
 * pipeline (GooglePostImageGenerator) is untouched and remains the image
 * provider for Google post images.
 */
class OpenAiTextProvider extends AbstractOpenAiCompatibleTextProvider
{
    public function providerSlug(): string
    {
        return 'openai';
    }

    protected function baseUrl(): string
    {
        return (string) config('services.greplio.ai_manager.providers.openai.base_url', 'https://api.openai.com/v1');
    }

    protected function apiKey(): string
    {
        return (string) config('services.greplio.ai_manager.providers.openai.api_key');
    }

    protected function model(): string
    {
        return (string) config('services.greplio.ai_manager.providers.openai.model', 'gpt-4.1-mini');
    }

    protected function protocol(): string
    {
        return self::PROTOCOL_RESPONSES;
    }
}
