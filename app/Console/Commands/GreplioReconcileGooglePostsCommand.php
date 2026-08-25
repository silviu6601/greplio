<?php

namespace App\Console\Commands;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:reconcile-google-posts
    {--tenant-id= : Restrict to a tenant UUID}
    {--location-id= : Restrict to a location ID}
    {--dry-run : Show what would reconcile without calling Bundle}
    {--json : Emit a JSON summary}')]
#[Description('Automatically reconcile submitted Google Business posts against Bundle.social with bounded backoff.')]
class GreplioReconcileGooglePostsCommand extends Command
{
    public function handle(BundleGooglePostPublisher $publisher): int
    {
        $json = (bool) $this->option('json');
        $dryRun = (bool) $this->option('dry-run');

        $query = LocationSeoSuggestion::query()
            ->whereNotNull('provider_post_id')
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_SUBMITTED,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_PUBLISHING,
                BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
                BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE,
            ])
            ->where(function ($q): void {
                $q->whereNull('next_reconcile_at')->orWhere('next_reconcile_at', '<=', now());
            })
            ->whereNot(function ($q): void {
                $q->where('publish_status', BundleGooglePostPublisher::STATUS_SCHEDULED)
                    ->whereNotNull('scheduled_for')
                    ->where('scheduled_for', '>', now());
            })
            ->with(['location']);

        $tenantId = $this->option('tenant-id');
        $locationId = $this->option('location-id');

        if (filled($tenantId)) {
            $query->where('tenant_id', $tenantId);
        }

        if (filled($locationId)) {
            $query->where('location_id', $locationId);
        }

        $records = $query->get();
        $results = [];

        foreach ($records as $post) {
            if ($post->reconcile_attempts >= 48) {
                $results[] = [
                    'id' => $post->id,
                    'location' => $post->location?->name,
                    'status' => $post->publish_status,
                    'action' => 'skipped',
                    'reason' => 'Reconciliation retry limit reached.',
                ];

                continue;
            }

            if ($dryRun) {
                $results[] = [
                    'id' => $post->id,
                    'location' => $post->location?->name,
                    'status' => $post->publish_status,
                    'action' => 'would_reconcile',
                ];

                continue;
            }

            $post = $publisher->reconcile($post);
            $results[] = [
                'id' => $post->id,
                'location' => $post->location?->name,
                'status' => $post->publish_status,
                'provider_post_id' => $post->provider_post_id,
                'action' => 'reconciled',
            ];
        }

        $summary = [
            'reconciled' => count($results),
            'dry_run' => $dryRun,
            'records' => $results,
        ];

        if ($json) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($results as $record) {
            $this->line(sprintf(
                '#%s %s: %s (%s)',
                $record['id'],
                $record['location'] ?? '-',
                $record['action'],
                $record['status'] ?? '-',
            ));
        }

        return self::SUCCESS;
    }
}
