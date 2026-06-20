<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use InvalidArgumentException;

class GoogleBusinessProfileReadinessService
{
    public const REQUIRED_SCOPE = 'https://www.googleapis.com/auth/business.manage';

    public const LEGACY_SCOPE = 'https://www.googleapis.com/auth/plus.business.manage';

    /**
     * @return array{
     *     can_connect: bool,
     *     can_publish: bool,
     *     status: string,
     *     missing_configuration: array<int, string>,
     *     missing_location_requirements: array<int, string>,
     *     warnings: array<int, string>,
     *     required_scopes: array<int, string>,
     *     configured_scopes: array<int, string>,
     *     next_steps: array<int, string>,
     *     enabled: bool,
     *     has_client_id: bool,
     *     has_client_secret: bool,
     *     has_redirect_uri: bool,
     *     required_scope_present: bool,
     *     has_google_identity: bool,
     *     has_place_id_or_cid: bool,
     *     has_google_connection: bool,
     *     verification_status: string
     * }
     */
    public function readiness(?Tenant $tenant = null, ?Location $location = null): array
    {
        if ($tenant !== null && $location !== null && (int) $location->tenant_id !== (int) $tenant->id) {
            throw new InvalidArgumentException('Location does not belong to the selected tenant.');
        }

        $enabled = (bool) config('services.google_business_profile.enabled', false);
        $configuredScopes = $this->configuredScopes();
        $requiredScopePresent = in_array(self::REQUIRED_SCOPE, $configuredScopes, true)
            || in_array(self::LEGACY_SCOPE, $configuredScopes, true);
        $missingConfiguration = $this->missingConfiguration($enabled, $configuredScopes, $requiredScopePresent);

        $base = [
            'can_connect' => false,
            'can_publish' => false,
            'status' => 'disabled',
            'missing_configuration' => $missingConfiguration,
            'missing_location_requirements' => [],
            'warnings' => [],
            'required_scopes' => [self::REQUIRED_SCOPE],
            'configured_scopes' => $configuredScopes,
            'next_steps' => $this->nextSteps(),
            'enabled' => $enabled,
            'has_client_id' => filled(config('services.google_business_profile.client_id')),
            'has_client_secret' => filled(config('services.google_business_profile.client_secret')),
            'has_redirect_uri' => filled(config('services.google_business_profile.redirect_uri')),
            'required_scope_present' => $requiredScopePresent,
            'has_google_identity' => false,
            'has_place_id_or_cid' => false,
            'has_google_connection' => false,
            'verification_status' => 'unknown_not_checked',
        ];

        if (! $enabled) {
            return $base;
        }

        if ($missingConfiguration !== []) {
            return array_merge($base, ['status' => 'missing_config']);
        }

        $base['can_connect'] = true;

        if ($location === null) {
            return array_merge($base, ['status' => 'ready_for_oauth']);
        }

        $identity = $this->googleIdentityForLocation($location);
        $missingLocationRequirements = [];

        if ($identity === null) {
            $missingLocationRequirements[] = 'google_identity';
            $missingLocationRequirements[] = 'google_provider_link';

            return array_merge($base, [
                'status' => 'needs_location_identity',
                'missing_location_requirements' => $missingLocationRequirements,
            ]);
        }

        $hasPlaceIdOrCid = filled($identity->place_id)
            || filled($identity->cid)
            || filled(data_get($identity->metadata, 'place_id'))
            || filled(data_get($identity->metadata, 'cid'));
        $hasConnection = $this->hasGoogleConnection($identity);
        $verificationStatus = $this->verificationStatus($identity);

        if (! $hasPlaceIdOrCid) {
            $missingLocationRequirements[] = 'place_id_or_cid';
        }

        if ($location->status !== LocationStatus::ACTIVE) {
            $missingLocationRequirements[] = 'active_location';
        }

        $base = array_merge($base, [
            'has_google_identity' => true,
            'has_place_id_or_cid' => $hasPlaceIdOrCid,
            'has_google_connection' => $hasConnection,
            'verification_status' => $verificationStatus,
            'missing_location_requirements' => $missingLocationRequirements,
        ]);

        if ($missingLocationRequirements !== []) {
            return array_merge($base, ['status' => 'needs_location_identity']);
        }

        if (! $hasConnection) {
            return array_merge($base, ['status' => 'needs_google_connection']);
        }

        if ($verificationStatus !== 'verified') {
            return array_merge($base, [
                'status' => 'verification_unknown',
                'warnings' => ['verified_status_not_confirmed_locally'],
            ]);
        }

        return array_merge($base, [
            'can_publish' => true,
            'status' => 'ready_for_publish_when_connected',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function configuredScopes(): array
    {
        $configuredScopes = config('services.google_business_profile.scopes', '');

        if (is_array($configuredScopes)) {
            return array_values(array_filter(array_map('strval', $configuredScopes)));
        }

        return array_values(array_filter(preg_split('/[\s,]+/', (string) $configuredScopes) ?: []));
    }

    /**
     * @param  array<int, string>  $configuredScopes
     * @return array<int, string>
     */
    private function missingConfiguration(bool $enabled, array $configuredScopes, bool $requiredScopePresent): array
    {
        if (! $enabled) {
            return [];
        }

        $missing = [];

        if (blank(config('services.google_business_profile.client_id'))) {
            $missing[] = 'client_id';
        }

        if (blank(config('services.google_business_profile.client_secret'))) {
            $missing[] = 'client_secret';
        }

        if (blank(config('services.google_business_profile.redirect_uri'))) {
            $missing[] = 'redirect_uri';
        }

        if ($configuredScopes === [] || ! $requiredScopePresent) {
            $missing[] = 'business_manage_scope';
        }

        return $missing;
    }

    private function googleIdentityForLocation(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 WHEN place_id IS NOT NULL THEN 1 ELSE 2 END')
            ->latest('id')
            ->first();
    }

    private function hasGoogleConnection(ExternalLocationIdentity $identity): bool
    {
        return (bool) data_get($identity->metadata, 'google_business_profile_connected')
            || filled(data_get($identity->metadata, 'google_business_profile_connected_at'))
            || filled(data_get($identity->metadata, 'business_profile_account_id'))
            || filled(data_get($identity->metadata, 'business_profile_location_name'));
    }

    private function verificationStatus(ExternalLocationIdentity $identity): string
    {
        $verified = data_get($identity->metadata, 'verified')
            ?? data_get($identity->metadata, 'is_verified')
            ?? data_get($identity->metadata, 'google_business_profile_verified');

        if ($verified === true || $verified === 'true' || $verified === 1 || $verified === '1') {
            return 'verified';
        }

        if ($verified === false || $verified === 'false' || $verified === 0 || $verified === '0') {
            return 'not_verified';
        }

        $status = str((string) data_get($identity->metadata, 'verification_status'))
            ->lower()
            ->replace([' ', '-'], '_')
            ->toString();

        if (in_array($status, ['verified', 'verified_location'], true)) {
            return 'verified';
        }

        if (in_array($status, ['not_verified', 'unverified', 'pending'], true)) {
            return 'not_verified';
        }

        return 'unknown_not_checked';
    }

    /**
     * @return array<int, string>
     */
    private function nextSteps(): array
    {
        return [
            'Configure Google Cloud OAuth client.',
            'Add redirect URI.',
            'Request or enable Business Profile API access.',
            'Complete Google publishing setup.',
            'Match verified Google location.',
        ];
    }
}
