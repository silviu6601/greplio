<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessPublicReview;
use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Services\AiBrain\AiBrainException;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\ReviewManager\ReviewReplyService;
use Illuminate\Support\Str;
use Throwable;

/** Runs the existing AI features on fresh evidence and records what really happened. */
class BusinessTwinIntelligence
{
    private const DRAFTS_PER_RUN = 20;

    public function __construct(
        private readonly BusinessTwinService $twin,
        private readonly BusinessAssessmentService $assessments,
        private readonly ReviewReplyService $replies,
    ) {}

    public function run(Location $location, string $trigger): void
    {
        $this->analyse($location, $trigger);
        $this->draftReplies($location, $trigger);
    }

    private function analyse(Location $location, string $trigger): void
    {
        $fingerprint = $this->fingerprint($location);
        $last = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('operation', 'intelligence')
            ->where('status', 'completed')->latest('id')->first();
        $run = $this->open($location, 'intelligence', $trigger);
        // For an analysis run this column holds the fingerprint of the evidence it read.
        $run->provider_task_id = $fingerprint;

        if ($last?->provider_task_id === $fingerprint) {
            $this->close($run, 'skipped', 'evidence_unchanged');

            return;
        }
        $previous = $location->businessAssessments()->where('status', 'completed')->max('id');

        try {
            $assessment = $this->assessments->run($location, 'daily');
        } catch (Throwable $exception) {
            report($exception);
            $this->close($run, 'failed', $exception instanceof AiBrainException ? $exception->category : 'The analysis could not be completed.');

            return;
        }

        if ($assessment === null) {
            $this->close($run, 'skipped', 'Automated management is paused for this business.');
        } elseif ($assessment->id <= (int) $previous) {
            $run->provider_task_id = null;
            $this->close($run, 'skipped', 'already_analysed_today');
        } else {
            $run->forceFill(['persisted_count' => count((array) $assessment->opportunities), 'changed' => true]);
            $this->close($run, 'completed');
        }
    }

    private function draftReplies(Location $location, string $trigger): void
    {
        $reviews = $location->businessReviews()->where('reply_status', 'unanswered')->whereNull('suggested_reply')
            ->where(fn ($query) => $query->whereNull('owner_reply')->orWhere('owner_reply', ''))
            ->latest('review_created_at')->limit(self::DRAFTS_PER_RUN)->get();

        if ($reviews->isEmpty()) {
            return;
        }
        $run = $this->open($location, 'review_drafts', $trigger);
        $run->requested_count = $reviews->count();
        $drafted = 0;
        $error = null;

        foreach ($reviews as $review) {
            try {
                $this->replies->draftUnanswered($review);
                $drafted++;
            } catch (Throwable $exception) {
                report($exception);
                $error = $exception instanceof AiBrainException ? $exception->category : 'Some drafts could not be prepared.';
            }
        }
        $run->forceFill(['returned_count' => $drafted, 'persisted_count' => $drafted]);
        $this->close($run, match (true) {
            $drafted === $reviews->count() => 'completed',
            $drafted > 0 => 'partial',
            default => 'failed',
        }, $error);
    }

    private function fingerprint(Location $location): string
    {
        return hash('sha256', (string) json_encode([
            $this->twin->latest($location)?->content_hash,
            $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->value('content_hash'),
            BusinessPublicReview::query()->where('location_id', $location->getKey())->orderBy('review_id')->get(['review_id', 'rating', 'review_text', 'owner_reply'])->toArray(),
            $location->businessReviews()->orderBy('id')->pluck('content_hash')->all(),
        ]));
    }

    private function open(Location $location, string $operation, string $trigger): BusinessTwinRun
    {
        return BusinessTwinRun::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(),
            'source' => 'greplio', 'operation' => $operation, 'trigger' => $trigger, 'status' => 'processing',
            'google_location_id' => $location->google_location_id, 'requested_at' => now(),
        ]);
    }

    private function close(BusinessTwinRun $run, string $status, ?string $error = null): void
    {
        $run->forceFill(['status' => $status, 'error' => $error, 'completed_at' => now()])->save();
    }
}
