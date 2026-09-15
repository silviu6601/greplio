<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25B.4 (productionised in 25C) — DIRECT_CONTACT must be based on a real,
 * verified contact path.
 *
 * Resolution order (first verified channel wins):
 *   1. configured AI reply contact email / phone (only when offline resolution
 *      is enabled and the value is present),
 *   2. the verified Google profile phone,
 *   3. the location phone,
 *   4. the verified profile / location website.
 *
 * When no path exists the block is `available = false` and DIRECT_CONTACT must
 * not be used. The configured `reply_contact_label` is only meaningful when a
 * real configured channel exists; it is never used as a stand-in destination.
 */
final class ReviewReplyDirectContactResolver
{
    /**
     * @param  array<string, mixed>|null  $profile
     * @param  array<string, mixed>  $location
     * @param  array<string, mixed>  $settings
     * @return array{available: bool, channel_type: ?string, label: ?string, source: ?string, share_number_allowed: bool}
     */
    public function resolve(?array $profile, array $location, array $settings): array
    {
        $offlineResolutionEnabled = (bool) ($settings['offline_resolution_enabled'] ?? false);
        $configuredEmail = $offlineResolutionEnabled ? trim((string) ($settings['reply_contact_email'] ?? '')) : '';
        $configuredPhone = $offlineResolutionEnabled ? trim((string) ($settings['reply_contact_phone'] ?? '')) : '';
        $configuredLabel = trim((string) ($settings['reply_contact_label'] ?? ''));

        if ($configuredEmail !== '') {
            return $this->channel('email', $configuredLabel !== '' ? $configuredLabel : 'email', 'configured_reply_contact', false);
        }

        if ($configuredPhone !== '') {
            return $this->channel('phone', $configuredLabel !== '' ? $configuredLabel : 'phone', 'configured_reply_contact', false);
        }

        $profilePhone = trim((string) ($profile['phone'] ?? ''));

        if ($profilePhone !== '') {
            return $this->channel('phone', 'phone', 'verified_profile', true);
        }

        $locationPhone = trim((string) ($location['phone'] ?? ''));

        if ($locationPhone !== '') {
            return $this->channel('phone', 'phone', 'location_record', true);
        }

        $profileWebsite = trim((string) ($profile['website'] ?? ''));

        if ($profileWebsite !== '') {
            return $this->channel('website', 'website', 'verified_profile', false);
        }

        $locationWebsite = trim((string) ($location['website_url'] ?? ''));

        if ($locationWebsite !== '') {
            return $this->channel('website', 'website', 'location_record', false);
        }

        return [
            'available' => false,
            'channel_type' => null,
            'label' => null,
            'source' => null,
            'share_number_allowed' => false,
        ];
    }

    /**
     * @return array{available: bool, channel_type: string, label: string, source: string, share_number_allowed: bool}
     */
    private function channel(string $channelType, string $label, string $source, bool $shareNumberAllowed): array
    {
        return [
            'available' => true,
            'channel_type' => $channelType,
            'label' => $label,
            'source' => $source,
            'share_number_allowed' => $shareNumberAllowed,
        ];
    }
}
