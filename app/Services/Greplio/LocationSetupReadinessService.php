<?php

namespace App\Services\Greplio;

use App\Models\Location;

class LocationSetupReadinessService
{
    public function check(Location $location): array
    {
        $hasIdentity = $location->externalLocationIdentities()->where('provider_slug', 'google')->exists();

        $checks = [
            $this->profileCheck($location),
            $this->googleIdentityCheck($location, $hasIdentity),
            $this->reviewSyncCheck($hasIdentity),
            $this->businessProfileCheck($hasIdentity),
            $this->businessUpdatesCheck($hasIdentity),
            $this->reviewRepliesCheck($hasIdentity),
            $this->riskAlertsCheck($hasIdentity),
            $this->qrAssetCheck($location, $hasIdentity),
            $this->seoSuggestionsCheck($location),
            $this->eventPostsCheck($location),
        ];

        $ready = count(array_filter($checks, fn ($c) => $c['status'] === 'ready'));
        $needsSetup = count(array_filter($checks, fn ($c) => $c['status'] === 'needs_setup'));
        $warnings = count(array_filter($checks, fn ($c) => $c['status'] === 'warning'));

        $overall = $needsSetup > 0 ? 'needs_setup' : ($warnings > 0 ? 'warning' : 'ready');

        return [
            'location_id' => $location->id,
            'location_name' => $location->name,
            'overall' => $overall,
            'ready_count' => $ready,
            'needs_setup_count' => $needsSetup,
            'warning_count' => $warnings,
            'checks' => $checks,
        ];
    }

    private function profileCheck(Location $l): array
    {
        $ready = filled($l->name) && (filled($l->city) || filled($l->address));

        return [
            'key' => 'profile',
            'label' => 'Location profile',
            'status' => $ready ? 'ready' : 'needs_setup',
            'explanation' => $ready ? 'Location name and city are set.' : 'Missing location name or city.',
            'next_step' => $ready ? null : 'Add business name and city in Location settings.',
            'blocking' => ! $ready,
        ];
    }

    private function googleIdentityCheck(Location $l, bool $hasIdentity): array
    {
        return [
            'key' => 'google_identity',
            'label' => 'Google identity',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'Connected to a Google Business Profile.' : 'No Google Business Profile linked.',
            'next_step' => $hasIdentity ? null : 'Add from Google search in Location settings.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function reviewSyncCheck(bool $hasIdentity): array
    {
        return [
            'key' => 'review_sync',
            'label' => 'Review sync',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'Reviews can be synced from Google.' : 'Requires Google identity.',
            'next_step' => $hasIdentity ? null : 'Add Google identity first.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function businessProfileCheck(bool $hasIdentity): array
    {
        return [
            'key' => 'business_profile',
            'label' => 'Business profile sync',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'Profile data can be synced.' : 'Requires Google identity.',
            'next_step' => $hasIdentity ? null : 'Add Google identity first.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function businessUpdatesCheck(bool $hasIdentity): array
    {
        return [
            'key' => 'business_updates',
            'label' => 'Business updates sync',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'Posts and updates can be synced.' : 'Requires Google identity.',
            'next_step' => $hasIdentity ? null : 'Add Google identity first.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function reviewRepliesCheck(bool $hasIdentity): array
    {
        return [
            'key' => 'review_replies',
            'label' => 'AI review replies',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'AI reply drafts can be generated.' : 'Requires Google identity and review sync.',
            'next_step' => $hasIdentity ? null : 'Add Google identity and sync reviews.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function riskAlertsCheck(bool $hasIdentity): array
    {
        return [
            'key' => 'risk_alerts',
            'label' => 'Risk alerts',
            'status' => $hasIdentity ? 'ready' : 'needs_setup',
            'explanation' => $hasIdentity ? 'Risk alerts can be generated.' : 'Requires Google identity and review sync.',
            'next_step' => $hasIdentity ? null : 'Add Google identity and sync reviews.',
            'blocking' => ! $hasIdentity,
        ];
    }

    private function qrAssetCheck(Location $l, bool $hasIdentity): array
    {
        $ready = filled($l->name);

        return [
            'key' => 'qr_asset',
            'label' => 'QR review asset',
            'status' => $ready ? 'ready' : 'needs_setup',
            'explanation' => $ready ? 'QR code assets can be generated.' : 'Location name is required.',
            'next_step' => $ready ? null : 'Add business name in Location settings.',
            'blocking' => ! $ready,
        ];
    }

    private function seoSuggestionsCheck(Location $l): array
    {
        $ready = filled($l->name) && (filled($l->city) || filled($l->state));

        return [
            'key' => 'seo_suggestions',
            'label' => 'SEO suggestions',
            'status' => $ready ? 'ready' : 'needs_setup',
            'explanation' => $ready ? 'Local SEO suggestions can be generated.' : 'Requires city or state context.',
            'next_step' => $ready ? null : 'Add city in Location settings.',
            'blocking' => ! $ready,
        ];
    }

    private function eventPostsCheck(Location $l): array
    {
        $ready = filled($l->name) && (filled($l->city) || filled($l->state) || filled($l->country));

        return [
            'key' => 'event_posts',
            'label' => 'Event posts',
            'status' => $ready ? 'ready' : 'needs_setup',
            'explanation' => $ready ? 'Event-based post ideas can be generated.' : 'Requires city or region context.',
            'next_step' => $ready ? null : 'Add city or region in Location settings.',
            'blocking' => ! $ready,
        ];
    }
}
