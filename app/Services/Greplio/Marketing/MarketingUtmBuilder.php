<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\MarketingPlatform;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;

/**
 * Optional, simple UTM support for marketing links.
 *
 * utm_source = platform, utm_medium = social, utm_campaign = configured
 * campaign, utm_content = the local marketing post reference. Existing query
 * parameters on the destination URL are preserved.
 */
class MarketingUtmBuilder
{
    public function forPlatform(?string $url, MarketingPlatform $platform, MarketingPost $post): ?string
    {
        if (blank($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }

        $campaign = MarketingSetting::current()->resolvedUtmCampaign();
        $medium = (string) config('services.greplio.marketing.utm.medium', 'social');

        $query = [
            'utm_source' => strtolower($platform->bundlePlatform()),
            'utm_medium' => $medium,
            'utm_campaign' => $campaign,
            'utm_content' => (string) $post->uuid,
        ];

        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        parse_str($parts['query'] ?? '', $existing);
        $merged = array_merge($existing, $query);

        $rebuilt = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');

        if (isset($parts['port'])) {
            $rebuilt .= ':'.$parts['port'];
        }

        $rebuilt .= $parts['path'] ?? '';

        return $rebuilt.'?'.http_build_query($merged);
    }
}
