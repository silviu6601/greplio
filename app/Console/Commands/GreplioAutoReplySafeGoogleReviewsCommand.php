<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\SocialAuditLogger;
use App\Services\Greplio\ReviewReplyApprovalEligibilityService;
use App\Services\Greplio\ReviewReplyApprovalService;
use App\Services\Greplio\ReviewReplyAutomationEligibilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('greplio:auto-reply-safe-google-reviews
    {--dry-run : Inspect eligible reviews without posting}
    {--execute : Post replies to eligible reviews}
    {--tenant-id= : Limit processing to one tenant}
    {--location-id= : Limit processing to one location}
    {--limit=1 : Maximum number of reviews to process}
    {--mode=auto_safe_only : auto_safe_only, approval_required, or all}')]
#[Description('Safely auto-post 5-star Google review replies through Bundle.social.')]
class GreplioAutoReplySafeGoogleReviewsCommand extends Command
{
    public function __construct(
        private readonly ReviewReplyAutomationEligibilityService $eligibilityService,
        private readonly ReviewReplyApprovalEligibilityService $approvalEligibilityService,
        private readonly ReviewReplyApprovalService $approvalService,
        private readonly BundleReviewReplyPublisher $publisher,
        private readonly SocialAuditLogger $auditLogger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $runAllowed = filter_var(env('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN'), FILTER_VALIDATE_BOOL);

        if (app()->environment('production')
            && ! $runAllowed) {
            $this->error('Automatic review replies are disabled in production unless GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN=true.');

            return self::FAILURE;
        }

        if ($execute && ! $runAllowed) {
            $this->error('Automatic review reply execution requires GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN=true.');

            return self::FAILURE;
        }

        $limit = max(1, (int) ($this->option('limit') ?: 1));
        $tenantId = $this->option('tenant-id');
        $locationId = $this->option('location-id');
        $mode = $this->option('mode') ?: 'auto_safe_only';

        if ($mode === 'approval_required') {
            return $this->handleApprovalRequired($limit, $tenantId, $locationId, $execute);
        }

        if ($mode === 'all') {
            $autoResult = $this->handleAutoSafe($limit, $tenantId, $locationId, $execute);
            $approvalResult = $this->handleApprovalRequired($limit, $tenantId, $locationId, $execute);

            return $autoResult === self::FAILURE || $approvalResult === self::FAILURE
                ? self::FAILURE
                : self::SUCCESS;
        }

        return $this->handleAutoSafe($limit, $tenantId, $locationId, $execute);
    }

    private function handleAutoSafe(int $limit, ?string $tenantId, ?string $locationId, bool $execute): int
    {
        $posted = 0;
        $eligibleSeen = 0;
        $skipped = 0;
        $failed = 0;

        $reviews = Review::query()
            ->with(['location.monitoringSetting', 'latestReportabilityAnalysis', 'replyDrafts'])
            ->where('rating', 5)
            ->whereIn('provider_slug', ['google', 'google-business-profile', 'dataforseo'])
            ->when($tenantId, fn ($query) => $query->where('tenant_id', (int) $tenantId))
            ->when($locationId, fn ($query) => $query->where('location_id', (int) $locationId))
            ->latest('id')
            ->limit($limit * 20)
            ->get();

        foreach ($reviews as $review) {
            if ($execute && $posted >= $limit) {
                break;
            }

            if (! $execute && $eligibleSeen >= $limit) {
                break;
            }

            $eligibility = $this->eligibilityService->evaluate($review);

            if (! $eligibility['eligible']) {
                $skipped++;
                $this->recordAudit($review, $execute ? 'execute' : 'dry_run', 'skipped', implode(' ', $eligibility['reasons']));
                $this->line(sprintf('SKIP review=%d reason=%s', $review->id, implode(' | ', $eligibility['reasons'])));

                continue;
            }

            $eligibleSeen++;

            if (! $execute) {
                $this->recordAudit($review, 'dry_run', 'skipped', 'Eligible in dry-run; no write was attempted.');
                $this->line(sprintf('ELIGIBLE review=%d rating=5 draft=%s', $review->id, str($eligibility['draft_text'])->limit(40)));

                continue;
            }

            $tenant = Tenant::query()->find($review->tenant_id);

            if ($tenant === null) {
                $failed++;
                $this->recordAudit($review, 'execute', 'failed', 'Tenant not found.');

                continue;
            }

            try {
                $result = $this->publisher->publishAutomation($review, $tenant, (string) $eligibility['draft_text']);
                $posted++;
                $this->recordAudit($review, 'execute', 'posted', 'Posted by automation.', $result['bundle_review_id'] ?? null);
                $this->line(sprintf('POSTED review=%d bundle=%s', $review->id, $this->sanitizedId($result['bundle_review_id'] ?? null)));
            } catch (Throwable $exception) {
                $failed++;
                $this->recordAudit($review, 'execute', 'failed', $exception->getMessage());
                $this->warn(sprintf('FAILED review=%d reason=%s', $review->id, $exception->getMessage()));
            }
        }

        $this->info(sprintf('Summary: mode=%s eligible=%d skipped=%d posted=%d failed=%d', $execute ? 'execute' : 'dry_run', $eligibleSeen, $skipped, $posted, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function handleApprovalRequired(int $limit, ?string $tenantId, ?string $locationId, bool $execute): int
    {
        $created = 0;
        $eligibleSeen = 0;
        $skipped = 0;
        $failed = 0;

        $reviews = Review::query()
            ->with(['location.monitoringSetting', 'latestReportabilityAnalysis', 'replyDrafts'])
            ->whereIn('rating', [4, 5])
            ->whereIn('provider_slug', ['google', 'google-business-profile', 'dataforseo'])
            ->when($tenantId, fn ($query) => $query->where('tenant_id', (int) $tenantId))
            ->when($locationId, fn ($query) => $query->where('location_id', (int) $locationId))
            ->latest('id')
            ->limit($limit * 20)
            ->get();

        foreach ($reviews as $review) {
            if ($execute && $created >= $limit) {
                break;
            }

            if (! $execute && $eligibleSeen >= $limit) {
                break;
            }

            $eligibility = $this->approvalEligibilityService->evaluate($review);

            if (! $eligibility['eligible']) {
                $skipped++;
                $this->recordAudit($review, $execute ? 'execute' : 'dry_run', 'skipped', implode(' ', $eligibility['reasons']));
                $this->line(sprintf('SKIP approval review=%d reason=%s', $review->id, implode(' | ', $eligibility['reasons'])));

                continue;
            }

            $eligibleSeen++;

            if (! $execute) {
                $this->recordAudit($review, 'dry_run', 'skipped', 'Approval eligible in dry-run.');
                $this->line(sprintf('APPROVAL_ELIGIBLE review=%d rating=%d', $review->id, $review->rating));

                continue;
            }

            try {
                $this->approvalService->createPendingApproval($review);
                $created++;
                $this->recordAudit($review, 'execute', 'created', 'Pending approval created.');
                $this->line(sprintf('APPROVAL_CREATED review=%d', $review->id));
            } catch (Throwable $exception) {
                $failed++;
                $this->recordAudit($review, 'execute', 'failed', $exception->getMessage());
                $this->warn(sprintf('APPROVAL_FAILED review=%d reason=%s', $review->id, $exception->getMessage()));
            }
        }

        $this->info(sprintf('Approval summary: mode=%s eligible=%d skipped=%d created=%d failed=%d', $execute ? 'execute' : 'dry_run', $eligibleSeen, $skipped, $created, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function recordAudit(Review $review, string $mode, string $result, string $reason, ?string $bundleReviewId = null): void
    {
        $tenant = Tenant::query()->find($review->tenant_id);

        if ($tenant === null) {
            return;
        }

        $this->auditLogger->record(
            $tenant,
            'review_reply_automation',
            null,
            $review,
            [
                'action' => 'auto_review_reply',
                'mode' => $mode,
                'result' => $result,
                'reason' => $reason,
                'bundle_review_id' => $bundleReviewId,
                'review_id' => $review->id,
                'location_id' => $review->location_id,
                'system_actor' => true,
            ],
        );
    }

    private function sanitizedId(?string $id): string
    {
        if (blank($id)) {
            return '-';
        }

        return substr($id, 0, 8).'...'.substr($id, -6);
    }
}
