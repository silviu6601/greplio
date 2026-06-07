<?php

namespace App\Services\Greplio;

class ReviewReplyProviderCapabilityService
{
    /**
     * @return array{provider: string, can_publish: bool, reason: string, required_configuration: array<int, string>}
     */
    public function capability(string $provider): array
    {
        $provider = str($provider)->lower()->toString();

        if ($provider === 'google') {
            return [
                'provider' => 'google',
                'can_publish' => false,
                'reason' => 'not_configured',
                'required_configuration' => ['official_google_business_profile_reply_integration'],
            ];
        }

        if ($provider === 'dataforseo') {
            return [
                'provider' => 'dataforseo',
                'can_publish' => false,
                'reason' => 'not_a_reply_publishing_provider',
                'required_configuration' => ['official_reply_publishing_provider'],
            ];
        }

        return [
            'provider' => $provider,
            'can_publish' => false,
            'reason' => 'unsupported_provider',
            'required_configuration' => ['supported_reply_publishing_provider'],
        ];
    }
}
