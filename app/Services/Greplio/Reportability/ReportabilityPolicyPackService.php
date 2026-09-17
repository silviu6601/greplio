<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\ReportabilityPolicyCategory;
use App\Models\ReportabilityPolicyPack;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Step 27A.1 — the structured, frozen Google review policy pack the
 * reportability intelligence reads.
 *
 * Greplio never browses per review. The official Google help/policy sources are
 * refreshed once by the existing mechanism, that refresh is frozen into one
 * immutable row (reportability_policy_packs) and every analysis in a benchmark
 * reads that same row. Clearing caches, running tests or refreshing the pages
 * again cannot rotate the pack a benchmark is pinned to.
 */
class ReportabilityPolicyPackService
{
    public function __construct(
        private GooglePolicyValidationService $policyValidation,
        private GoogleReviewPolicySourceService $policySources,
    ) {}

    /**
     * The pack the next analysis must use: the frozen one when a version is
     * configured or available, otherwise a derived pack built from the official
     * taxonomy (never from the retired loose labels).
     *
     * @return array<string, mixed>
     */
    public function pack(): array
    {
        $pinned = $this->pinned();

        if ($pinned !== null) {
            return $pinned->payload + ['pinned' => true, 'pinned_version' => $pinned->version];
        }

        return $this->derivedPack();
    }

    public function packHash(): string
    {
        return (string) ($this->pack()['hash'] ?? '');
    }

    /**
     * Refresh the official Google sources once and freeze the result as an
     * immutable snapshot. Idempotent: re-freezing the same content returns the
     * existing row instead of creating a second version.
     */
    public function pinOfficialSnapshot(bool $refresh = true): ReportabilityPolicyPack
    {
        if ($refresh && ! $this->policySources->refreshEnabled()) {
            throw new RuntimeException('google_review_policy_refresh_disabled');
        }

        $refreshResult = $refresh
            ? $this->policySources->refreshOfficialSources(dryRun: false, force: true)
            : null;

        $payload = $this->buildFrozenPayload($refreshResult);
        $existing = ReportabilityPolicyPack::query()->where('hash', $payload['hash'])->first();

        if ($existing !== null) {
            return $existing;
        }

        return ReportabilityPolicyPack::query()->create([
            'version' => $payload['version'],
            'hash' => $payload['hash'],
            'category_version' => $payload['category_version'],
            'refreshed_at' => $payload['refreshed_at'],
            'frozen_at' => $payload['frozen_at'],
            'source_status' => $payload['source_status'],
            'official_sources' => $payload['sources'],
            'categories' => $payload['categories'],
            'payload' => $payload,
        ]);
    }

    /**
     * The frozen pack a benchmark must use, or null when nothing is pinned yet.
     */
    public function pinned(?string $version = null): ?ReportabilityPolicyPack
    {
        $version ??= (string) config('services.greplio.reportability_policy_pack_version', '');
        $query = ReportabilityPolicyPack::query();

        if ($version !== '') {
            return $query->where('version', $version)->first();
        }

        return $query->orderByDesc('frozen_at')->orderByDesc('id')->first();
    }

    /**
     * Pin the runtime to one frozen pack version (used by the benchmark).
     */
    public function usePinnedVersion(?string $version): void
    {
        config()->set('services.greplio.reportability_policy_pack_version', $version);
    }

    public function taxonomyVersion(): string
    {
        return hash('sha256', json_encode($this->categories(), JSON_THROW_ON_ERROR));
    }

    /**
     * The bounded internal taxonomy: exactly the review-relevant categories of
     * the current official Google policy pack.
     *
     * @return array<int, array<string, mixed>>
     */
    public function categories(): array
    {
        $categories = [];

        foreach (ReportabilityPolicyCategory::definitions() as $code => $definition) {
            $categories[] = $definition + ['code' => $code];
        }

        return $categories;
    }

    /**
     * @return array<int, string>
     */
    public function categoryCodes(): array
    {
        return ReportabilityPolicyCategory::codes();
    }

    /**
     * The safe, structured guidance handed to the model (never raw pages, never
     * retired quality labels).
     *
     * @return array<string, mixed>
     */
    public function guidance(): array
    {
        return [
            'principle' => 'A review is reportable when the review text itself shows a current Google policy problem. A negative, harsh or unfair experience is not a policy problem.',
            'categories' => $this->categories(),
            'rules' => [
                'report_only_with_an_exact_current_google_policy_category',
                'low_quality_information_and_not_helpful_are_not_google_policy_concepts',
                'a_review_with_no_written_text_has_no_content_basis',
                'a_negative_harsh_or_unfair_experience_is_not_a_policy_violation',
                'the_review_text_is_evidence_of_a_claim_not_proof',
                'allegations_against_the_business_are_not_reviewer_policy_violations',
                'never_invent_identity_motive_or_fabrication',
                'never_promise_removal',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $refreshResult
     * @return array<string, mixed>
     */
    private function buildFrozenPayload(?array $refreshResult): array
    {
        $snapshot = $this->policyValidation->currentSnapshot();
        $sources = $this->officialSources();
        $refreshedAt = $this->refreshedAt($snapshot, $sources);
        $content = [
            'category_version' => $this->taxonomyVersion(),
            'source_status' => (string) ($snapshot['policy_source_status'] ?? 'unknown'),
            'official_sources' => $sources,
            'categories' => $this->categories(),
            'guidance' => $this->guidance(),
        ];
        $hash = hash('sha256', json_encode($content + ['refreshed_at' => $refreshedAt], JSON_THROW_ON_ERROR));
        $version = 'reportability-policy-pack:'.Carbon::parse($refreshedAt ?? now())->format('Ymd').'-'.substr($hash, 0, 12);

        return [
            'version' => $version,
            'hash' => $hash,
            'category_version' => $content['category_version'],
            'refreshed_at' => $refreshedAt,
            'frozen_at' => now()->toIso8601String(),
            'source_status' => $content['source_status'],
            'sources' => $sources,
            'categories' => $content['categories'],
            'guidance' => $content['guidance'],
            'refresh' => $refreshResult === null ? null : [
                'sources_refreshed' => (int) ($refreshResult['refreshed'] ?? 0),
                'source_failures' => (int) ($refreshResult['failed'] ?? 0),
            ],
        ];
    }

    /**
     * Derived (unpinned) pack: same official taxonomy, but version and hash are
     * derived from the structured taxonomy only, so a page-byte refresh cannot
     * silently rotate the taxonomy. Benchmarks always use a frozen row instead.
     *
     * @return array<string, mixed>
     */
    private function derivedPack(): array
    {
        $snapshot = $this->policyValidation->currentSnapshot();
        $sources = $this->officialSources();
        $content = [
            'category_version' => $this->taxonomyVersion(),
            'categories' => $this->categories(),
            'guidance' => $this->guidance(),
        ];
        $hash = hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));

        return $content + [
            'version' => 'reportability-policy-pack:derived-'.substr($hash, 0, 12),
            'hash' => $hash,
            'refreshed_at' => $this->refreshedAt($snapshot, $sources),
            'source_status' => (string) ($snapshot['policy_source_status'] ?? 'unknown'),
            'sources' => $sources,
            'pinned' => false,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function officialSources(): array
    {
        return array_values(array_map(fn (array $source): array => [
            'title' => (string) ($source['title'] ?? ''),
            'url' => (string) ($source['url'] ?? ''),
            'type' => (string) ($source['source_type'] ?? ''),
            'last_checked_at' => $source['last_checked_at'] ?? null,
            'version_hash' => $source['version_hash'] ?? null,
            'http_status' => data_get($source, 'metadata.http_status'),
        ], $this->policySources->sources()));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, array<string, mixed>>  $sources
     */
    private function refreshedAt(array $snapshot, array $sources): ?string
    {
        $value = $snapshot['policy_last_checked_at'] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $dates = array_values(array_filter(array_map(
            fn (array $source): ?string => is_string($source['last_checked_at'] ?? null) ? $source['last_checked_at'] : null,
            $sources,
        )));

        return $dates === [] ? null : max($dates);
    }
}
