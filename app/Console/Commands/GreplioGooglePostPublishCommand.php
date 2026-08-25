<?php

namespace App\Console\Commands;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:google-post-publish
    {--publish : Submit ready Google posts to Bundle.social for the verified Google destination}
    {--reconcile : Refresh provider state for submitted posts}
    {--dry-run : Show what would happen without making any HTTP call}
    {--tenant-id= : Restrict to a tenant UUID}
    {--location-id= : Restrict to a location ID}
    {--post-id= : Restrict to one LocationSeoSuggestion ID}
    {--json : Emit a JSON summary}')]
#[Description('Prepare, publish, and reconcile Google Business Profile posts via the verified Bundle.social destination. Never auto-publishes.')]
class GreplioGooglePostPublishCommand extends Command
{
    public function handle(BundleGooglePostPublisher $publisher): int
    {
        $json = (bool) $this->option('json');

        if (app()->environment() === 'production' && $this->option('publish')) {
            return $this->finish([
                'error' => 'Publishing is disabled in production for this command.',
            ], self::FAILURE, $json);
        }

        $publish = (bool) $this->option('publish');
        $reconcile = (bool) $this->option('reconcile');
        $dryRun = (bool) $this->option('dry-run');

        if ($publish === $reconcile) {
            return $this->finish([
                'error' => 'Choose exactly one of --publish or --reconcile.',
            ], self::FAILURE, $json);
        }

        $query = LocationSeoSuggestion::query()
            ->whereIn('suggestion_type', ['event_post_draft', 'google_post', 'review_driven_content', 'seasonal_content', 'local_event_content', 'offer', 'event', 'product_service'])
            ->with(['location', 'eventOpportunity']);

        $tenantId = $this->option('tenant-id');
        $locationId = $this->option('location-id');
        $postId = $this->option('post-id');

        if (filled($tenantId)) {
            $query->where('tenant_id', $tenantId);
        }

        if (filled($locationId)) {
            $query->where('location_id', $locationId);
        }

        if (filled($postId)) {
            $query->whereKey($postId);
        }

        $records = $query->get();
        $changed = [];

        foreach ($records as $post) {
            if ($publish) {
                $assertion = $publisher->assertPublishable($post);
                if (! $assertion['ok']) {
                    $changed[] = [
                        'id' => $post->id,
                        'location' => $post->location?->name,
                        'status' => $post->publish_status,
                        'action' => 'skipped',
                        'reason' => $assertion['reason'],
                    ];
                    continue;
                }

                if ($dryRun) {
                    $changed[] = [
                        'id' => $post->id,
                        'location' => $post->location?->name,
                        'status' => 'ready',
                        'action' => 'would_publish',
                        'image' => $post->post_image_url,
                    ];
                    continue;
                }

                $publisher->publish($post);
                $changed[] = [
                    'id' => $post->id,
                    'location' => $post->location?->name,
                    'status' => $post->refresh()->publish_status,
                    'provider_post_id' => $post->provider_post_id,
                    'action' => 'submitted',
                ];
                continue;
            }

            if (blank($post->provider_post_id)) {
                $changed[] = [
                    'id' => $post->id,
                    'location' => $post->location?->name,
                    'status' => $post->publish_status,
                    'action' => 'skipped',
                    'reason' => 'No provider post id to reconcile.',
                ];
                continue;
            }

            if ($dryRun) {
                $changed[] = [
                    'id' => $post->id,
                    'location' => $post->location?->name,
                    'status' => $post->publish_status,
                    'action' => 'would_reconcile',
                ];
                continue;
            }

            $post = $publisher->reconcile($post);
            $changed[] = [
                'id' => $post->id,
                'location' => $post->location?->name,
                'status' => $post->publish_status,
                'provider_post_id' => $post->provider_post_id,
                'action' => 'reconciled',
            ];
        }

        return $this->finish([
            'mode' => $publish ? 'publish' : 'reconcile',
            'dry_run' => $dryRun,
            'records' => $changed,
            'total' => count($changed),
        ], self::SUCCESS, $json);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function finish(array $data, int $code, bool $json): int
    {
        if ($json) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $code;
        }

        foreach ($data as $key => $value) {
            if ($key === 'records') {
                $this->line('records:');
                foreach ($value as $record) {
                    $this->line(sprintf(
                        "  #%s %s: %s (%s)%s",
                        $record['id'],
                        $record['location'] ?? '-',
                        $record['action'],
                        $record['status'] ?? '-',
                        isset($record['reason']) ? ' — '.$record['reason'] : '',
                    ));
                }
                continue;
            }

            $this->line(sprintf('%s: %s', $key, is_scalar($value) ? (string) $value : json_encode($value)));
        }

        return $code;
    }
}
