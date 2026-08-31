<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannel;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use Illuminate\Support\Str;

/**
 * Step 8A — privacy-conscious tracked review link.
 *
 * One opaque random token per campaign recipient. A click records the click
 * and immediately redirects every eligible recipient to the SAME canonical
 * Google review destination. A click means "review link clicked", never
 * "review submitted". Tokens never contain email, phone, name, tenant, or
 * location identifiers.
 */
class ReviewRequestTrackedLinkService
{
    public function ensureToken(ReviewRequestCampaignRecipient $campaignRecipient): string
    {
        if (filled($campaignRecipient->tracking_token)) {
            return (string) $campaignRecipient->tracking_token;
        }

        $token = Str::random(40);
        $campaignRecipient->update(['tracking_token' => $token]);

        return $token;
    }

    public function trackedUrl(ReviewRequestCampaignRecipient $campaignRecipient): ?string
    {
        $campaignRecipient->loadMissing('campaign');

        if ($campaignRecipient->campaign === null || ! filled($campaignRecipient->campaign->review_url)) {
            return null;
        }

        if (! in_array($campaignRecipient->campaign->channel, [ReviewRequestChannel::EMAIL, ReviewRequestChannel::SMS], true)) {
            return null;
        }

        return route('review-request-campaign.tracked-link', [
            'token' => $this->ensureToken($campaignRecipient),
        ]);
    }

    public function recordClick(string $token): ?ReviewRequestCampaign
    {
        $campaignRecipient = ReviewRequestCampaignRecipient::query()
            ->with('campaign')
            ->where('tracking_token', $token)
            ->first();

        if ($campaignRecipient === null || $campaignRecipient->campaign === null || ! filled($campaignRecipient->campaign->review_url)) {
            return null;
        }

        ReviewRequestCampaignRecipient::query()
            ->whereKey($campaignRecipient->id)
            ->update([
                'click_count' => (int) $campaignRecipient->click_count + 1,
                'clicked_at' => $campaignRecipient->clicked_at ?? now(),
            ]);

        return $campaignRecipient->campaign;
    }
}
