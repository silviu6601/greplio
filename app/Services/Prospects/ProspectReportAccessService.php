<?php

namespace App\Services\Prospects;

use App\Models\AiExecution;
use App\Models\ProspectContact;
use App\Models\ProspectEvent;
use App\Models\ProspectOutreachDraft;
use App\Models\ProspectProviderCall;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\User;
use App\Services\GrowthReport\GrowthReportStore;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProspectReportAccessService
{
    public function issueToken(ProspectReport $report): string
    {
        $existing = trim((string) ($report->public_token_encrypted ?? ''));

        if (strlen($existing) >= 40 && filled($report->public_token_hash)) {
            return $existing;
        }

        $token = Str::random(64);
        $report->forceFill([
            'public_token_hash' => hash('sha256', $token),
            'public_token_encrypted' => $token,
        ])->save();

        return $token;
    }

    /** Recorded as an event, so the account keeps the report without a schema change. */
    public function claim(User $user, string $uuid): void
    {
        $report = ProspectReport::query()->where('uuid', $uuid)->first();
        if (! $report instanceof ProspectReport || ! $report->isPubliclyAvailable() || $this->claimed($user)->contains($report->getKey())) {
            return;
        }
        ProspectEvent::query()->create([
            'prospect_search_id' => $report->prospect_search_id,
            'prospect_report_id' => $report->getKey(),
            'event' => 'report_claimed',
            'metadata' => ['user_id' => $user->getKey()],
        ]);
    }

    /** @return Collection<int, int> report ids this account continued from, newest first */
    public function claimed(User $user): Collection
    {
        return ProspectEvent::query()->where('event', 'report_claimed')->where('metadata->user_id', $user->getKey())->latest('id')->pluck('prospect_report_id');
    }

    public function resolve(string $token): ProspectReport
    {
        if (strlen($token) < 40 || strlen($token) > 128) {
            abort(404);
        }

        $report = ProspectReport::query()
            ->where('public_token_hash', hash('sha256', $token))
            ->with('search')
            ->first();

        abort_unless($report instanceof ProspectReport && ($report->isPubliclyAvailable() || $this->savedBySignedInUser($report)), 404, 'This report is unavailable or has expired.');

        return $report;
    }

    private function savedBySignedInUser(ProspectReport $report): bool
    {
        $user = auth()->user();

        return $user instanceof User && $report->isAvailableToOwner() && $this->claimed($user)->contains($report->getKey());
    }

    public function recordView(ProspectReport $report, Request $request, string $event = 'report_viewed'): void
    {
        $agent = mb_strtolower((string) $request->userAgent());

        if (preg_match('/bot|crawler|spider|preview|slack|discord|facebook|linkedin|twitter/i', $agent) === 1) {
            return;
        }

        ProspectEvent::query()->create([
            'prospect_search_id' => $report->prospect_search_id,
            'prospect_report_id' => $report->getKey(),
            'event' => $event,
            'metadata' => [
                'language' => mb_substr((string) $request->getPreferredLanguage(), 0, 20),
                'device_class' => preg_match('/mobile|android|iphone/i', $agent) === 1 ? 'mobile' : 'other',
            ],
        ]);
    }

    /**
     * @param  array{email: string, contact_consent: bool, marketing_consent: bool}  $data
     */
    public function saveContact(ProspectReport $report, array $data): ProspectContact
    {
        $existingSuppression = ProspectContact::query()
            ->where('email', $data['email'])
            ->where('suppressed', true)
            ->exists();

        return ProspectContact::query()->updateOrCreate(
            ['prospect_report_id' => $report->getKey(), 'email' => $data['email']],
            [
                'contact_consent' => $data['contact_consent'],
                'marketing_consent' => $data['marketing_consent'] && ! $existingSuppression,
                'suppressed' => $existingSuppression,
                'suppressed_at' => $existingSuppression ? now() : null,
            ],
        );
    }

    public function revoke(ProspectReport $report): void
    {
        $report->forceFill([
            'revoked_at' => now(),
            'status' => 'revoked',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'public_token_encrypted' => null,
        ])->save();
        ProspectEvent::query()->create([
            'prospect_search_id' => $report->prospect_search_id,
            'prospect_report_id' => $report->getKey(),
            'event' => 'report_revoked',
        ]);
        app(GrowthReportStore::class)->forget($report);
    }

    public function purgeExpired(): array
    {
        return DB::transaction(function (): array {
            $searches = ProspectSearch::query()
                ->where('expires_at', '<=', now())
                ->whereIn('status', ['completed', 'unresolved', 'failed'])
                ->update([
                    'candidates' => null,
                    'source_metadata' => null,
                    'status' => 'expired',
                    'updated_at' => now(),
                ]);
            // A report saved to an account outlives its public link, up to the data retention date.
            $saved = ProspectEvent::query()->where('event', 'report_claimed')->pluck('prospect_report_id');
            $reportQuery = ProspectReport::query()
                ->where(function ($query) use ($saved): void {
                    $query->where(fn ($public) => $public->where('expires_at', '<=', now())
                        ->whereNot(fn ($kept) => $kept->whereIn('id', $saved)->whereNotNull('retention_expires_at')->where('retention_expires_at', '>', now())))
                        ->orWhereNotNull('revoked_at')
                        ->orWhere(function ($retention): void {
                            $retention->whereNotNull('retention_expires_at')
                                ->where('retention_expires_at', '<=', now());
                        });
                });
            $reportIds = (clone $reportQuery)->pluck('id');
            $reports = $reportQuery
                ->update([
                    'status' => 'retention_expired',
                    'business_snapshot' => null,
                    'coverage_summary' => null,
                    'section_analysis' => null,
                    'evidence_graph' => null,
                    'website_evidence' => null,
                    'competitor_comparison' => null,
                    'search_visibility' => null,
                    'strengths' => null,
                    'opportunities' => null,
                    'profile_snapshot' => null,
                    'source_comparison' => null,
                    'business_data' => null,
                    'local_visibility' => null,
                    'google_search_keywords' => null,
                    'search_demand' => null,
                    'search_intelligence' => null,
                    'prepared_work' => null,
                    'management_plan' => null,
                    'business_understanding' => null,
                    'readiness_score' => null,
                    'readiness_score_methodology' => null,
                    'address' => null,
                    'category' => null,
                    'cid' => null,
                    'summary' => 'This public data snapshot has expired.',
                    'limitations' => ['The provider-content retention period ended.'],
                    'source_metadata' => null,
                    'public_token_encrypted' => null,
                    'updated_at' => now(),
                ]);

            ProspectReport::query()->whereIn('id', $reportIds)->get(['id', 'uuid'])->each(fn (ProspectReport $report) => app(GrowthReportStore::class)->forget($report));

            // The token hash is unique, so each old link is replaced separately.
            foreach ($reportIds as $reportId) {
                ProspectReport::query()->whereKey($reportId)->update(['public_token_hash' => hash('sha256', Str::random(64))]);
            }

            ProspectOutreachDraft::query()->whereIn('prospect_report_id', $reportIds)->delete();
            ProspectProviderCall::query()
                ->whereIn('prospect_report_id', $reportIds)
                ->update(['result' => null, 'error_message' => null]);
            ProspectContact::query()
                ->whereIn('prospect_report_id', $reportIds)
                ->where('suppressed', false)
                ->delete();
            ProspectProviderCall::query()
                ->whereNotNull('prospect_search_id')
                ->whereIn('prospect_search_id', ProspectSearch::query()
                    ->where('expires_at', '<=', now())
                    ->select('id'))
                ->update(['result' => null, 'error_message' => null]);
            AiExecution::query()
                ->whereNotNull('retention_expires_at')
                ->where('retention_expires_at', '<=', now())
                ->update([
                    'input_summary' => null,
                    'output_summary' => null,
                    'source_references' => null,
                ]);
            $contacts = ProspectContact::query()
                ->where('created_at', '<=', now()->subDays(365))
                ->where('contact_consent', false)
                ->where('marketing_consent', false)
                ->delete();

            return compact('searches', 'reports', 'contacts');
        });
    }
}
