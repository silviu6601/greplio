<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;

/**
 * Step 31D — exact workflow routing.
 *
 * A CTA is only rendered when the authorized target still exists, belongs to
 * this tenant and location, is still actionable and still matches the decision.
 * Otherwise the CTA is suppressed and the pipeline recomputes.
 */
class LocalVisibilityAuthorizedTargetResolver
{
    /**
     * @param  array<string, mixed>  $decision  persisted decision row (as array)
     * @return array{url: ?string, valid: bool, reason: string, target_type: ?string, target_id: ?string}
     */
    public function resolve(Location $location, array $decision, ?Tenant $tenant = null): array
    {
        $tenant ??= Tenant::query()->find($location->tenant_id);
        $type = (string) ($decision['target_type'] ?? '');
        $targetId = $decision['target_id'] !== null ? (string) $decision['target_id'] : '';

        if ($tenant === null || $type === '' || $targetId === '') {
            return $this->invalid('no_authorized_target', $type ?: null, $targetId ?: null);
        }

        return match ($type) {
            LocalVisibilityActionRelevanceGate::TARGET_REVIEW_REQUEST_CAMPAIGN => $this->reviewCampaign($location, $tenant, (int) $targetId, $type, $targetId),
            LocalVisibilityActionRelevanceGate::TARGET_PROFILE_HEALTH_ISSUE => $this->profileIssue($location, $tenant, (int) $targetId, $type, $targetId),
            /* Measurement prerequisite: the customer fixes the location itself. */
            'location_settings' => [
                'url' => LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', $tenant),
                'valid' => true,
                'reason' => 'location_settings_actionable',
                'target_type' => $type,
                'target_id' => (string) $location->id,
            ],
            default => $this->invalid('unsupported_target_type', $type, $targetId),
        };
    }

    /**
     * @return array{url: ?string, valid: bool, reason: string, target_type: ?string, target_id: ?string}
     */
    private function reviewCampaign(Location $location, Tenant $tenant, int $campaignId, string $type, string $targetId): array
    {
        $campaign = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereKey($campaignId)
            ->first();

        if ($campaign === null) {
            return $this->invalid('review_campaign_not_found', $type, $targetId);
        }

        if (! in_array((string) $campaign->status, ['draft', 'scheduled'], true)) {
            return $this->invalid('review_campaign_not_actionable:'.$campaign->status, $type, $targetId);
        }

        return [
            'url' => ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign], true, 'dashboard', $tenant),
            'valid' => true,
            'reason' => 'review_campaign_actionable',
            'target_type' => $type,
            'target_id' => (string) $campaign->id,
        ];
    }

    /**
     * @return array{url: ?string, valid: bool, reason: string, target_type: ?string, target_id: ?string}
     */
    private function profileIssue(Location $location, Tenant $tenant, int $issueId, string $type, string $targetId): array
    {
        $issue = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereKey($issueId)
            ->first();

        if ($issue === null) {
            return $this->invalid('profile_issue_not_found', $type, $targetId);
        }

        if ((string) $issue->status !== GoogleProfileHealthIssueStatus::NEEDS_ACTION) {
            return $this->invalid('profile_issue_not_actionable:'.$issue->status, $type, $targetId);
        }

        $verification = (array) $issue->verification;

        if (($verification['result'] ?? null) === 'verified_fixed' || ($verification['exists'] ?? null) === false) {
            return $this->invalid('profile_issue_predicate_not_present', $type, $targetId);
        }

        return [
            /* Profile Health is the workflow that owns this exact issue. */
            'url' => GoogleProfileHealth::getUrl([], true, 'dashboard', $tenant).'?tableFilters[status][value]=needs_action',
            'valid' => true,
            'reason' => 'profile_issue_actionable',
            'target_type' => $type,
            'target_id' => (string) $issue->id,
        ];
    }

    /**
     * @return array{url: ?string, valid: bool, reason: string, target_type: ?string, target_id: ?string}
     */
    private function invalid(string $reason, ?string $type, ?string $targetId): array
    {
        return [
            'url' => null,
            'valid' => false,
            'reason' => $reason,
            'target_type' => $type,
            'target_id' => $targetId,
        ];
    }
}
