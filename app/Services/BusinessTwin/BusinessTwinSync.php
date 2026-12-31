<?php

namespace App\Services\BusinessTwin;

use App\Jobs\PrepareTwinIntelligence;
use App\Jobs\SyncBusinessTwin;
use App\Models\BusinessReviewImport;
use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\PublicBusinessObservationService;
use App\Services\Prospects\ProspectSettingsService;
use App\Services\ReviewManager\ReviewIngestionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one acquisition engine for onboarding, manual refresh and later schedules.
 * Every step is recorded, and a failed step never removes what an earlier one stored.
 */
class BusinessTwinSync
{
    public const REVIEW_DEPTH = 100;

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly BusinessTwinService $twin,
        private readonly GoogleProfileReadService $profiles,
        private readonly PublicBusinessObservationService $observations,
        private readonly ReviewIngestionService $reviews,
        private readonly ProspectSettingsService $prospects,
        private readonly BusinessTwinSchedule $schedule,
        private readonly WebsiteEvidenceService $website,
    ) {}

    public function sync(Location $location, string $trigger): void
    {
        if (! $location->isGoogleConnected()) {
            return;
        }
        $lock = Cache::lock('business-twin:'.$location->getKey(), 600);

        if (! $lock->get()) {
            return;
        }

        $period = Context::get('provider_period');

        try {
            // A daily observation is bought once per business and local day, never answered from yesterday.
            if ($trigger === 'daily') {
                Context::add('provider_period', 'daily:'.$this->schedule->localDate($location));
            }
            // A scheduled run repeats only what has no answer yet today.
            $owed = fn (string $operation): bool => $trigger !== 'daily' || ! $this->schedule->done($location, $operation);
            $snapshot = $owed('authorized_profile') ? $this->authorizedProfile($location, $trigger) : null;
            $context = $this->context($location, $snapshot);
            $identity = $owed('public_profile')
                ? $this->publicProfile($location, $trigger, $context)
                : (array) ($this->twin->latest($location)?->identity ?? []);

            if ($owed('public_reviews')) {
                $this->startReviews($location, $trigger, $identity + $context);
            }
            if ($owed('authorized_reviews')) {
                $this->authorizedReviews($location, $trigger);
            }
            $this->websiteEvidence($location, $trigger);
        } finally {
            $period === null ? Context::forget('provider_period') : Context::add('provider_period', $period);
            $lock->release();
        }
        $this->analyseWhenSettled($location, $trigger);
    }

    /** Weekly, or when the website address changes. It costs nothing and never stops the rest. */
    private function websiteEvidence(Location $location, string $trigger): void
    {
        if (! $this->website->due($location)) {
            return;
        }
        $run = $this->open($location, 'website', 'website_evidence', $trigger);

        try {
            $status = $this->website->refresh($location);
        } catch (Throwable $e) {
            report($e);
            $status = 'failed';
        }
        $status === 'available' ? $this->close($run, 'completed') : $this->close($run, 'failed', $status);
    }

    /** Analysis follows collection: it starts once nothing is still waiting on a provider. */
    private function analyseWhenSettled(Location $location, string $trigger): void
    {
        $waiting = BusinessTwinRun::query()->where('location_id', $location->getKey())
            ->where('source', '!=', 'greplio')->whereIn('status', BusinessTwinRun::OPEN)->exists();

        if (! $waiting && $this->twin->latest($location) !== null) {
            // Useful profile actions exist from the stored business facts alone, before any AI
            // wording or growth-provider operation; the AI assessment can refine them later.
            app(BusinessRecommendations::class)->ensureDeterministic($location);
            PrepareTwinIntelligence::dispatch($location->getKey(), $trigger)->onQueue('ai');
        }
    }

    /** Fetches what is still queued with the provider. Reading is free, so it is safe to repeat. */
    public function reconcile(BusinessTwinRun $run): BusinessTwinRun
    {
        $lock = Cache::lock('business-twin-run:'.$run->getKey(), 300);

        if (! $lock->get()) {
            return $run;
        }

        try {
            $run->refresh();
            $location = $run->location;

            if (! in_array($run->status, BusinessTwinRun::OPEN, true)) {
                return $run;
            }
            if (! $this->stillSameBusiness($location, $run)) {
                return $this->close($run, 'cancelled', 'The Google connection changed before this finished.');
            }
            if ($run->operation === 'authorized_reviews') {
                $run = $this->readImport($location, $run);

                if (! in_array($run->status, BusinessTwinRun::OPEN, true)) {
                    $this->analyseWhenSettled($location, $run->trigger);
                }

                return $run;
            }
            $purchase = $run->provider_task_id === null ? null
                : ProviderPurchase::query()->where('task_id', $run->provider_task_id)->latest('id')->first();

            if ($purchase === null && $run->source !== 'dataforseo') {
                // A free read that a stopped worker never finished is simply tried again.
                return $run->requested_at->lt(now()->subMinutes(15))
                    ? $this->close($run, 'failed', 'The collection stopped before finishing.')
                    : $run;
            }

            if ($purchase === null) {
                // Nothing to read: the request may or may not have reached the provider.
                return $run->requested_at->lt(now()->subMinutes(15))
                    ? $this->close($run, 'submit_unknown', 'No task identifier was recorded, so nothing is sent again automatically.')
                    : $run;
            }

            try {
                $answer = $this->client->readReviews($purchase);
            } catch (ProfileOptimizationException $e) {
                return $this->wait($run, 'retrying', $e->category);
            }
            $run->provider_status_code = (string) $answer['code'];

            $run = match ($answer['state']) {
                'completed' => $this->applyReviews($location, $run, $answer['items'], $purchase->fetched_at ?? now()),
                'failed' => $this->close($run, 'failed', 'The provider could not complete the review request.'),
                'abandoned' => $this->close($run, 'failed', 'The provider did not finish this task.'),
                default => $this->wait($run, 'processing'),
            };

            if (! in_array($run->status, BusinessTwinRun::OPEN, true)) {
                $this->analyseWhenSettled($location, $run->trigger);
            }

            return $run;
        } finally {
            $lock->release();
        }
    }

    private function authorizedProfile(Location $location, string $trigger): ?ProfileSnapshot
    {
        $run = $this->open($location, 'bundle_social', 'authorized_profile', $trigger);

        try {
            $snapshot = $this->profiles->freshSnapshot($location, force: $trigger !== 'onboarding');
        } catch (Throwable $e) {
            $this->close($run, 'failed', $e instanceof ProfileOptimizationException ? $e->category : 'The connected profile could not be read.');

            return null;
        }
        $this->close($run, ['completed' => 'completed', 'partial' => 'partial'][$snapshot->status] ?? 'failed', $snapshot->error_message);

        return $snapshot->status === 'failed' ? null : $snapshot;
    }

    /** @return array{place_id: ?string, cid: ?string, location_name: ?string, language: string, match_method: ?string} */
    private function context(Location $location, ?ProfileSnapshot $snapshot): array
    {
        $known = $this->twin->latest($location)?->identity ?? [];
        // A failed read must not change the search area, which would buy the same data again.
        $snapshot ??= $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first();
        $normalized = (array) ($snapshot?->normalized ?? []);
        $placeId = data_get($snapshot?->provider_metadata, 'place_id') ?: data_get($normalized, 'metadata.placeId') ?: ($known['place_id'] ?? null);
        preg_match('/[?&]cid=(\d+)/', (string) data_get($normalized, 'metadata.mapsUri'), $matches);
        $cid = ($matches[1] ?? null) ?: ($known['cid'] ?? null);
        // An unknown country stays unknown: a European business is never searched for in the United States.
        $country = strtoupper((string) (data_get($normalized, 'address.regionCode') ?: data_get($normalized, 'service_area.regionCode')));
        $name = $this->observations->dataForSeoLocationName(
            (string) data_get($normalized, 'address.locality'),
            (string) data_get($normalized, 'address.administrativeArea'),
            $country,
        );
        $method = $placeId ? 'place_id' : ($cid ? 'cid' : null);

        // Name and address search only when Google gave no identifier; it demands corroboration.
        if ($method === null && $snapshot !== null) {
            $observed = $this->observations->observe($location, $snapshot);

            if ($observed->identity_match_status === 'matched') {
                $placeId = data_get($observed->normalized, 'place_id');
                $cid = data_get($observed->normalized, 'cid');
                $method = 'name_address_corroborated';
            }
        }

        return [
            'place_id' => $placeId,
            'cid' => $cid,
            // A service-area business has no street address, so the country is the search area.
            'location_name' => $name ?: ($known['location_name'] ?? ($country === '' ? null : $this->observations->countryName($country))),
            'language' => Str::of((string) data_get($normalized, 'metadata.languageCode', data_get($normalized, 'language_code', 'en')))->before('-')->lower()->toString() ?: 'en',
            'match_method' => $method,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed> the identity now known
     */
    private function publicProfile(Location $location, string $trigger, array $context): array
    {
        $run = $this->open($location, 'dataforseo', 'public_profile', $trigger, 'submitting');

        if ($context['place_id'] === null && $context['cid'] === null) {
            $this->close($run, 'failed', 'identity_unresolved');

            return [];
        }

        if ($context['location_name'] === null) {
            $this->close($run, 'failed', 'geography_unknown');

            return [];
        }

        try {
            $response = $this->client->businessInfoByIdentityLive($context['location_name'], $context['place_id'], $context['cid'], $context['language']);
        } catch (ProfileOptimizationException $e) {
            $this->close($run, $this->failureStatus($e->category), $e->category);

            return [];
        }
        $wrapper = (array) ($response['items'][0] ?? []);
        $items = (array) ($wrapper['items'] ?? []);
        $key = $context['place_id'] !== null ? 'place_id' : 'cid';
        $item = collect($items)->first(fn (mixed $item): bool => (string) data_get($item, $key) === (string) $context[$key]);
        $run->returned_count = count($items);

        if ($item === null) {
            // An exact identifier mismatch is never downgraded to a name match.
            $this->close($run, 'failed', $items === [] ? 'no_result' : 'identity_mismatch');

            return [];
        }
        if (! $this->stillSameBusiness($location->refresh(), $run)) {
            $this->close($run, 'cancelled', 'The Google connection changed before this finished.');

            return [];
        }
        $identity = [
            'place_id' => data_get($item, 'place_id'), 'cid' => data_get($item, 'cid'), 'feature_id' => data_get($item, 'feature_id'),
            'match_status' => 'matched', 'match_method' => $context['match_method'], 'location_name' => $context['location_name'],
        ];
        $run->provider_task_id = ($response['task_id'] ?? '') ?: null;
        $result = $this->twin->recordProfile($location, $identity, (array) $item, $this->time($wrapper['datetime'] ?? null) ?? now());
        $run->forceFill(['version' => $result['version'], 'changed' => $result['changed'], 'persisted_count' => 1]);
        $this->close($run, 'completed');

        return $identity;
    }

    /** @param  array<string, mixed>  $context */
    private function startReviews(Location $location, string $trigger, array $context): void
    {
        $waiting = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('operation', 'public_reviews')
            ->where('google_location_id', $location->google_location_id)->whereIn('status', ['submitted', 'processing', 'retrying'])->exists();

        if ($waiting) {
            return;
        }
        $run = $this->open($location, 'dataforseo', 'public_reviews', $trigger, 'submitting');
        $depth = $this->twin->reviewDepth($location, $trigger);
        $run->requested_count = $depth;

        if (($context['place_id'] ?? null) === null && ($context['cid'] ?? null) === null) {
            $this->close($run, 'failed', 'identity_unresolved');

            return;
        }

        if ($context['location_name'] === null) {
            $this->close($run, 'failed', 'geography_unknown');

            return;
        }

        try {
            $purchase = $this->client->startReviews($context['location_name'], $context['place_id'], $context['cid'], $context['language'], $depth, $run->uuid);
        } catch (ProfileOptimizationException $e) {
            $this->close($run, $this->failureStatus($e->category), $e->category);

            return;
        }
        $run->forceFill(['status' => 'submitted', 'provider_task_id' => $purchase->task_id, 'next_retry_at' => now()->addMinute()])->save();

        if ($purchase->status === 'completed') {
            $this->applyReviews($location, $run, $purchase->items(), $purchase->fetched_at ?? now());
        }
    }

    /** @param  array<int, mixed>  $result */
    private function applyReviews(Location $location, BusinessTwinRun $run, array $result, Carbon $observedAt): BusinessTwinRun
    {
        $wrapper = (array) ($result[0] ?? []);
        $identity = $this->twin->latest($location)?->identity ?? [];

        foreach (['place_id', 'cid'] as $key) {
            if (filled($wrapper[$key] ?? null) && filled($identity[$key] ?? null) && (string) $wrapper[$key] !== (string) $identity[$key]) {
                return $this->close($run, 'failed', 'identity_mismatch');
            }
        }
        $latest = $this->twin->latest($location);

        // Only a zero the provider states is a zero; a null or missing total stays unknown.
        if (empty($wrapper['items']) && ! isset($wrapper['reviews_count']) && data_get($latest?->public_profile, 'reputation.review_total') === 0) {
            $wrapper['reviews_count'] = 0;
        }
        $saved = $this->twin->recordReviews($location, $wrapper, (int) ($run->requested_count ?: self::REVIEW_DEPTH), $observedAt);
        $run->forceFill(['returned_count' => $saved['returned'], 'persisted_count' => $saved['distinct'], 'version' => $saved['version'], 'changed' => $saved['changed']]);

        return $this->close($run, $saved['coverage'] === 'partial' ? 'partial' : 'completed',
            $saved['coverage'] === 'unknown' ? 'review_total_unknown' : null);
    }

    /** The reply inbox stays the source for replying; this only brings it up to date. */
    private function authorizedReviews(Location $location, string $trigger): void
    {
        $run = $this->open($location, 'bundle_social', 'authorized_reviews', $trigger);

        try {
            $import = $this->reviews->synchronize($location);
        } catch (Throwable) {
            $this->close($run, 'failed', 'The connected reviews could not be read.');

            return;
        }

        if ($import === null) {
            $run->persisted_count = $location->businessReviews()->count();
            $this->close($run, 'skipped', 'monthly_import_allowance_used');

            return;
        }
        // The import this run is waiting for, never merely the newest one for the business.
        $run->forceFill(['provider_task_id' => $import->uuid, 'requested_count' => $import->requested_count]);
        $this->recordImport($location, $run, $import);
    }

    /** An import that is still running is waited for, not reported as a partial result. */
    private function recordImport(Location $location, BusinessTwinRun $run, BusinessReviewImport $import): BusinessTwinRun
    {
        $run->persisted_count = $location->businessReviews()->count();
        $run->returned_count = $import->imported_count;

        if ($import->isFinished()) {
            return $this->close($run, $import->status);
        }
        if ($run->requested_at->lt(now()->subDay())) {
            return $this->close($run, 'partial', 'The provider did not finish the review import.');
        }

        $run = $this->wait($run, 'processing', $import->status === 'rate_limited' ? 'rate_limited' : null);
        $reset = $import->status === 'rate_limited' ? $this->reviews->rateLimitReset($import) : null;

        if ($reset?->isFuture()) {
            $run->forceFill(['next_retry_at' => $reset])->save();
        }

        return $run;
    }

    private function readImport(Location $location, BusinessTwinRun $run): BusinessTwinRun
    {
        $import = $location->businessReviewImports()->where('uuid', $run->provider_task_id)->first();

        if ($import === null) {
            return $this->close($run, 'failed', 'The connected reviews could not be read.');
        }

        try {
            return $this->recordImport($location, $run, $this->reviews->poll($import));
        } catch (Throwable) {
            return $run->requested_at->lt(now()->subDay())
                ? $this->close($run, 'failed', 'The connected reviews could not be read.')
                : $this->wait($run, 'retrying', 'provider_unavailable');
        }
    }

    /** A collection stopped by the spending pause starts by itself once the pause is lifted. */
    public function resumePaused(): void
    {
        if (config('services.dataforseo.spending_paused') || $this->prospects->paused()) {
            return;
        }
        BusinessTwinRun::query()->where('source', 'dataforseo')
            ->whereIn('id', BusinessTwinRun::query()->selectRaw('max(id)')->where('source', 'dataforseo')->groupBy('location_id', 'operation'))
            ->where('status', 'paused')->where('error', 'provider_paused')
            ->pluck('location_id')->unique()->each(fn (int $id) => SyncBusinessTwin::dispatch($id));
    }

    private function open(Location $location, string $source, string $operation, string $trigger, string $status = 'processing'): BusinessTwinRun
    {
        return BusinessTwinRun::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(),
            'source' => $source, 'operation' => $operation, 'trigger' => $trigger, 'status' => $status,
            'google_location_id' => $location->google_location_id, 'requested_at' => now(),
        ]);
    }

    private function close(BusinessTwinRun $run, string $status, ?string $error = null): BusinessTwinRun
    {
        $run->forceFill(['status' => $status, 'error' => $error === null ? null : mb_substr($error, 0, 300), 'completed_at' => now(), 'next_retry_at' => null])->save();

        return $run;
    }

    private function wait(BusinessTwinRun $run, string $status, ?string $error = null): BusinessTwinRun
    {
        $run->forceFill([
            'status' => $status, 'error' => $error, 'attempts' => $run->attempts + 1, 'last_polled_at' => now(),
            'next_retry_at' => now()->addMinutes(min(60, 2 ** min(6, $run->attempts - 1))),
        ])->save();

        return $run;
    }

    private function failureStatus(string $category): string
    {
        return match ($category) {
            'provider_paused', 'provider_out_of_funds', 'provider_safeguard' => 'paused',
            'provider_unavailable', 'provider_held' => 'submit_unknown',
            default => 'failed',
        };
    }

    private function stillSameBusiness(?Location $location, BusinessTwinRun $run): bool
    {
        return $location !== null && $location->isGoogleConnected() && $location->google_location_id === $run->google_location_id;
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
