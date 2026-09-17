<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\GoogleReviewReportCategory;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\GoogleReviewPolicySourceService;

/**
 * Step 27A — the structured, versioned Google review policy pack the
 * reportability intelligence reads.
 *
 * Greplio never browses per review: the official Google help/policy sources are
 * refreshed periodically by the existing mechanism, and the analysis only ever
 * receives this bounded structured guidance.
 */
class ReportabilityPolicyPackService
{
    public function __construct(
        private GooglePolicyValidationService $policyValidation,
        private GoogleReviewPolicySourceService $policySources,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function pack(): array
    {
        $snapshot = $this->policyValidation->currentSnapshot();

        return [
            'version' => (string) ($snapshot['policy_snapshot_version'] ?? 'unknown'),
            'category_version' => (string) ($snapshot['policy_category_version'] ?? 'unknown'),
            'fallback_pack_version' => $snapshot['fallback_policy_pack_version'] ?? null,
            'source_status' => (string) ($snapshot['policy_source_status'] ?? 'unknown'),
            'refreshed_at' => $snapshot['policy_last_checked_at'] ?? null,
            'stale' => (bool) ($snapshot['stale'] ?? false),
            'sources' => array_map(fn (array $source): array => [
                'title' => (string) ($source['title'] ?? ''),
                'url' => (string) ($source['url'] ?? ''),
                'type' => (string) ($source['type'] ?? ''),
                'last_checked_at' => $source['last_checked_at'] ?? null,
                'version_hash' => $source['version_hash'] ?? null,
                'http_status' => data_get($source, 'metadata.http_status'),
            ], array_values((array) ($snapshot['policy_sources'] ?? []))),
            'categories' => $this->categories(),
            'guidance' => $this->guidance(),
        ];
    }

    /**
     * The bounded internal taxonomy: exactly the categories of the current
     * official pack, each with the plain-language description a manager reads.
     *
     * @return array<int, array{code: string, label: string, description: string}>
     */
    public function categories(): array
    {
        $snapshot = $this->policyValidation->currentSnapshot();
        $categories = array_values((array) ($snapshot['policy_categories'] ?? []));
        $labels = GoogleReviewReportCategory::options();
        $descriptions = GoogleReviewReportCategory::descriptions();

        $out = [];

        foreach ($categories as $category) {
            $code = (string) $category;
            $out[] = [
                'code' => $code,
                'label' => (string) ($labels[$code] ?? $code),
                'description' => (string) ($descriptions[$code] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    public function categoryCodes(): array
    {
        return array_map(fn (array $category): string => $category['code'], $this->categories());
    }

    /**
     * The safe, structured guidance handed to the model (never raw pages).
     *
     * @return array<string, mixed>
     */
    public function guidance(): array
    {
        return [
            'principle' => 'A review is reportable when the review text itself shows a current Google policy problem. A negative, harsh or unfair experience is not a policy problem.',
            'categories' => $this->categories(),
            'rule_pack' => $this->policySources->safePolicyRulePack(),
            'summaries' => $this->policySources->safePolicySummaries(),
        ];
    }
}
