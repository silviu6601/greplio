<?php

namespace App\Services\Greplio;

use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\GooglePostImageGeneration;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Orchestrates durable asynchronous Google Post image generation.
 *
 * The UI only creates a request row and queues a job — it never waits on the
 * provider. A job may attach a result only while its request is the current
 * one AND the post has no explicit customer-selected image (customer choice
 * always wins).
 */
class GooglePostImageGenerationService
{
    /**
     * Step 29C — a request that never leaves queued/generating (for example a
     * worker killed mid-generation) must not leave the customer staring at a
     * loading state. After this window the UI reports a normal failure and the
     * customer can retry.
     */
    public const STALE_AFTER_SECONDS = 900;

    public function startForPost(LocationSeoSuggestion $post, ?int $userId = null): GooglePostImageGeneration
    {
        return DB::transaction(function () use ($post, $userId): GooglePostImageGeneration {
            $this->supersedeActive($post);

            $request = GooglePostImageGeneration::query()->create([
                'tenant_id' => $post->tenant_id,
                'location_id' => $post->location_id,
                'post_id' => $post->id,
                'request_token' => (string) Str::uuid(),
                'context_fingerprint' => $this->fingerprintFor($post),
                'status' => GooglePostImageGeneration::STATUS_QUEUED,
                'requested_by_user_id' => $userId,
                'requested_at' => now(),
            ]);

            GenerateGooglePostImageJob::dispatch($request->id);

            return $request;
        });
    }

    public function supersedeActive(LocationSeoSuggestion $post): void
    {
        GooglePostImageGeneration::query()
            ->where('post_id', $post->id)
            ->whereIn('status', [
                GooglePostImageGeneration::STATUS_QUEUED,
                GooglePostImageGeneration::STATUS_GENERATING,
            ])
            ->update([
                'status' => GooglePostImageGeneration::STATUS_SUPERSEDED,
                'superseded_at' => now(),
            ]);
    }

    public function currentFor(LocationSeoSuggestion $post): ?GooglePostImageGeneration
    {
        return GooglePostImageGeneration::query()
            ->where('post_id', $post->id)
            ->orderByDesc('id')
            ->first();
    }

    public function activeFor(LocationSeoSuggestion $post): ?GooglePostImageGeneration
    {
        return GooglePostImageGeneration::query()
            ->where('post_id', $post->id)
            ->whereIn('status', [
                GooglePostImageGeneration::STATUS_QUEUED,
                GooglePostImageGeneration::STATUS_GENERATING,
            ])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Customer-safe UI state (raw enums never reach the UI).
     */
    public function uiStateFor(LocationSeoSuggestion $post): string
    {
        $request = $this->activeFor($post);
        if ($request !== null) {
            if ($this->isStale($request)) {
                return 'failed';
            }

            return $request->status === GooglePostImageGeneration::STATUS_GENERATING
                ? 'generating'
                : 'queued';
        }

        $last = $this->currentFor($post);
        if ($last?->status === GooglePostImageGeneration::STATUS_FAILED) {
            return 'failed';
        }

        if ($last?->status === GooglePostImageGeneration::STATUS_READY) {
            return 'ready';
        }

        return 'idle';
    }

    public function isStale(GooglePostImageGeneration $request): bool
    {
        $startedAt = $request->started_at ?? $request->requested_at;

        if ($startedAt === null) {
            return false;
        }

        /* Explicit comparison: Carbon's diff direction must not decide staleness. */
        return Carbon::parse((string) $startedAt)
            ->addSeconds(self::STALE_AFTER_SECONDS)
            ->lessThanOrEqualTo(now());
    }

    public function customerHasOverride(LocationSeoSuggestion $post): bool
    {
        $image = is_array(data_get($post, 'metadata.manager.image')) ? data_get($post, 'metadata.manager.image') : [];

        if (($image['customer_override'] ?? false) === true) {
            return true;
        }

        return in_array((string) ($image['image_source'] ?? ''), [
            'customer_upload',
            'approved_business_media',
            'approved_location_media',
            'user_selected',
            'LOCATION_MEDIA',
            'BUSINESS_MEDIA',
            'USER_SELECTED',
        ], true);
    }

    public function markCustomerOverride(LocationSeoSuggestion $post): void
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array(data_get($post, 'metadata.manager')) ? data_get($post, 'metadata.manager') : [];
        $image = is_array(data_get($post, 'metadata.manager.image')) ? data_get($post, 'metadata.manager.image') : [];
        $image['customer_override'] = true;
        $manager['image'] = $image;
        $metadata['manager'] = $manager;
        $post->forceFill(['metadata' => $metadata])->save();

        $this->supersedeActive($post);
    }

    private function fingerprintFor(LocationSeoSuggestion $post): string
    {
        $tenant = Tenant::query()->find($post->tenant_id);

        return $tenant !== null
            ? app(GoogleContentManagerVisualServices::class)->contextFor($post, $tenant)['fingerprint']
            : sha1('post:'.$post->id);
    }
}
