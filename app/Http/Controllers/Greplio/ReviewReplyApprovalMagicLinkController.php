<?php

namespace App\Http\Controllers\Greplio;

use App\Models\ReviewReplyApproval;
use App\Services\Greplio\ReviewReplyApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReviewReplyApprovalMagicLinkController
{
    public function show(ReviewReplyApproval $approval): View
    {
        return view('greplio.review-reply-approvals.magic', [
            'approval' => $approval->load(['review', 'location']),
            'magicLinkAllowed' => (bool) data_get($approval->metadata, 'magic_link_allowed', true),
        ]);
    }

    public function approve(ReviewReplyApproval $approval, ReviewReplyApprovalService $service): RedirectResponse
    {
        if (! (bool) data_get($approval->metadata, 'magic_link_allowed', true)) {
            return redirect()
                ->route('review-reply-approvals.magic.result', ['approval' => $approval])
                ->with('status', 'blocked');
        }

        $result = $service->approveAndPublish($approval, null);

        return redirect()
            ->route('review-reply-approvals.magic.result', ['approval' => $approval])
            ->with('status', 'approved')
            ->with('reply_verified', $result['reply_verified'] ?? false);
    }

    public function reject(Request $request, ReviewReplyApproval $approval, ReviewReplyApprovalService $service): RedirectResponse
    {
        $service->reject($approval, null, (string) $request->input('reason', ''));

        return redirect()
            ->route('review-reply-approvals.magic.result', ['approval' => $approval])
            ->with('status', 'rejected');
    }

    public function result(ReviewReplyApproval $approval): View
    {
        return view('greplio.review-reply-approvals.result', [
            'approval' => $approval->load(['review', 'location']),
            'status' => session('status', $approval->status),
        ]);
    }
}
