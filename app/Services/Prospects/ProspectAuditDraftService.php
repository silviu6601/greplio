<?php

namespace App\Services\Prospects;

use App\Models\ProspectAuditDraft;
use App\Models\ProspectSearch;
use Illuminate\Support\Str;

class ProspectAuditDraftService
{
    public function __construct(
        private readonly ProspectSearchFocusService $focus,
        private readonly ProspectSettingsService $settings,
    ) {}

    public function open(ProspectSearch $search, string $listingKey, string $anonymousSessionId): ProspectAuditDraft
    {
        $hash = hash('sha256', $anonymousSessionId);
        $existing = ProspectAuditDraft::query()
            ->where('anonymous_session_hash', $hash)
            ->where('listing_key', $listingKey)
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($existing instanceof ProspectAuditDraft) {
            return $existing;
        }

        $candidate = collect((array) $search->candidates)->firstWhere('key', $listingKey);

        if (! is_array($candidate)) {
            throw new ProspectIntelligenceException('listing_invalid', 'Select one of the listed public businesses.');
        }

        return ProspectAuditDraft::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => $search->getKey(),
            'anonymous_session_hash' => $hash,
            'listing_key' => $listingKey,
            'place_id' => $candidate['place_id'] ?? null,
            'cid' => $candidate['cid'] ?? null,
            'business_name' => (string) ($candidate['name'] ?? ''),
            'address' => $candidate['address'] ?? null,
            'category' => $candidate['category'] ?? null,
            'status' => 'selected',
            'expires_at' => now()->addHours(2),
        ]);
    }

    public function discover(ProspectAuditDraft $draft): ProspectAuditDraft
    {
        $draft->forceFill([
            'status' => 'discovering',
            'error_code' => null,
            'error_message' => null,
        ])->save();

        try {
            $result = $this->focus->discover($draft->search, $draft->listing_key);
            $draft->forceFill([
                'status' => 'ready',
                'keywords' => $result['keywords'],
                'geo_area' => $result['geo_area'],
                'source_metadata' => [
                    'context' => $result['context'],
                    'queries' => $result['queries'],
                    'intelligence' => $result['intelligence'],
                    'search_demand' => $result['search_demand'],
                    'observed_at' => now()->toIso8601String(),
                ],
            ])->save();
        } catch (\Throwable $exception) {
            $draft->forceFill([
                'status' => 'failed',
                'error_code' => $exception instanceof ProspectIntelligenceException
                    ? $exception->category
                    : 'search_focus_failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            ])->save();
        }

        return $draft->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $keywords
     * @param  array<string, mixed>|null  $geo
     */
    public function updateFocus(ProspectAuditDraft $draft, array $keywords, ?array $geo = null): ProspectAuditDraft
    {
        $existing = (array) $draft->keywords;
        $byKeyword = [];

        foreach ($existing as $row) {
            if (is_array($row) && filled($row['keyword'] ?? null)) {
                $byKeyword[mb_strtolower(trim((string) $row['keyword']))] = $row;
            }
        }

        $updated = [];

        foreach ($keywords as $row) {
            if (! is_array($row) || blank($row['keyword'] ?? null)) {
                continue;
            }

            $keyword = trim((string) $row['keyword']);
            $canonical = mb_strtolower($keyword);
            $updated[] = [
                ...($byKeyword[$canonical] ?? [
                    'intent' => 'commercial',
                    'search_volume_local' => null,
                    'search_volume_national' => null,
                    'demand_scope' => '',
                    'provenance' => 'owner_added',
                ]),
                'keyword' => mb_substr($keyword, 0, 120),
                'selected' => (bool) ($row['selected'] ?? true),
            ];
        }

        $selected = array_values(array_filter($updated, fn (array $row): bool => (bool) $row['selected']));

        if (count($selected) > 3) {
            throw new ProspectIntelligenceException('too_many_keywords', 'Choose up to three priority searches.');
        }

        if ($selected === []) {
            throw new ProspectIntelligenceException('no_keywords', 'Choose at least one search to measure.');
        }

        if (is_array($geo)) {
            $area = (array) $draft->geo_area;
            $locality = trim((string) ($geo['locality'] ?? $area['locality'] ?? ''));
            $radiusMiles = is_numeric($geo['radius_miles'] ?? null)
                ? max(1, min(50, (int) $geo['radius_miles']))
                : (int) ($area['radius_miles'] ?? 10);
            $draft->geo_area = [
                ...$area,
                'locality' => $locality !== '' ? mb_substr($locality, 0, 160) : null,
                'radius_miles' => $radiusMiles,
                'radius_meters' => (int) round($radiusMiles * 1609.344),
                'source' => 'owner_adjusted',
            ];
        }

        $draft->keywords = $updated;
        $draft->save();

        return $draft->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function preliminaryForReport(ProspectAuditDraft $draft): array
    {
        $metadata = (array) $draft->source_metadata;
        $selected = array_values(array_filter(
            (array) $draft->keywords,
            fn (array $row): bool => (bool) ($row['selected'] ?? false),
        ));

        return [
            'draft_uuid' => $draft->uuid,
            'keywords' => array_map(fn (array $row): string => (string) $row['keyword'], $selected),
            'context' => (array) ($metadata['context'] ?? []),
            'queries' => (array) ($metadata['queries'] ?? []),
            'intelligence' => (array) ($metadata['intelligence'] ?? []),
            'search_demand' => (array) ($metadata['search_demand'] ?? []),
            'geo_area' => (array) $draft->geo_area,
        ];
    }

    public function markAnalyzing(ProspectAuditDraft $draft, int $reportId): ProspectAuditDraft
    {
        $draft->forceFill([
            'status' => 'analyzing',
            'report_id' => $reportId,
            'error_code' => null,
            'error_message' => null,
        ])->save();

        return $draft->refresh();
    }
}
