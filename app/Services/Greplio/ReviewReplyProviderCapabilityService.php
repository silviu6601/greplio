<?php

namespace App\Services\Greplio;

use App\Models\Location;

class ReviewReplyProviderCapabilityService
{
    public function __construct(
        private readonly GoogleBusinessProfileReadinessService $googleBusinessProfileReadinessService,
    ) {}

    /**
     * @return array{provider: string, can_publish: bool, reason: string, required_configuration: array<int, string>, readiness?: array<string, mixed>}
     */
    public function capability(string $provider, ?Location $location = null): array
    {
        $provider = str($provider)->lower()->toString();

        if ($provider === 'google') {
            $readiness = $this->googleBusinessProfileReadinessService->readiness($location?->tenant, $location);

            return [
                'provider' => 'google',
                'can_publish' => (bool) $readiness['can_publish'],
                'reason' => $this->googleReason($readiness),
                'required_configuration' => array_values(array_unique(array_merge(
                    $readiness['missing_configuration'],
                    $readiness['missing_location_requirements'],
                    $readiness['required_scopes'],
                ))),
                'readiness' => $readiness,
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

    /**
     * @param  array<string, mixed>  $readiness
     */
    private function googleReason(array $readiness): string
    {
        return match ($readiness['status']) {
            'disabled', 'missing_config', 'needs_oauth_credentials' => 'missing_oauth_configuration',
            'needs_location_identity' => 'needs_location_identity',
            'needs_google_connection' => 'needs_google_oauth_connection',
            'verification_unknown' => 'verification_unknown',
            'ready_for_publish_when_connected' => 'ready',
            default => 'needs_google_oauth_connection',
        };
    }
}
