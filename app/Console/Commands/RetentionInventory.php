<?php

namespace App\Console\Commands;

use App\Constants\GoogleConnectionStatus;
use App\Models\BusinessPublicReview;
use App\Models\BusinessReview;
use App\Models\BusinessTwinVersion;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderPurchase;
use App\Services\ProfileOptimization\ProfileRetentionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('data-retention:inventory {--apply : Remove the connected content of disconnected locations. Cannot be undone.}')]
#[Description('Count held data by source and what is due for removal. Changes nothing without --apply.')]
class RetentionInventory extends Command
{
    public function handle(ProfileRetentionService $retention): int
    {
        // Not connected, yet holding reviews that came through a connection.
        $disconnected = Location::query()->where('google_connection_status', GoogleConnectionStatus::NOT_CONNECTED->value)
            ->whereHas('businessReviews', fn ($reviews) => $reviews->withTrashed()->where('provider', 'bundle_social'))
            ->get();
        $reviews = BusinessReview::withTrashed()->where('provider', 'bundle_social');
        $month = now()->subDays(30);

        $this->table(['Source', 'Held', 'Due for removal', 'Rule'], [
            ['Connected reviews (Google via bundle.social)', (clone $reviews)->count(),
                (clone $reviews)->where(fn ($q) => $q->where('last_synced_at', '<=', $month)->orWhereIn('location_id', $disconnected->modelKeys()))->count(), '30 days unread, or disconnect'],
            ['Connected profile readings', ProfileSnapshot::query()->count(), ProfileSnapshot::query()->where('expires_at', '<=', now())->count(), 'expiry, or disconnect'],
            ['Disconnected locations holding connected content', $disconnected->count(), $disconnected->count(), 'disconnect'],
            ['Public reviews (DataForSEO)', BusinessPublicReview::query()->count(), 0, 'kept until the location is deleted'],
            ['Public listing history (DataForSEO)', BusinessTwinVersion::query()->count(), 0, 'kept until the location is deleted'],
            ['Complete public provider answers', ProviderPurchase::query()->whereNotNull('result')->where('endpoint', 'like', '%business_data/google/%')->count(), 'daily job', '30 days, then results only'],
        ]);
        foreach ($disconnected as $location) {
            $this->line("Location {$location->getKey()} ({$location->name}): ".(clone $reviews)->where('location_id', $location->getKey())->count().' connected review(s).');
        }

        if ($this->option('apply')) {
            $removed = $disconnected->sum(fn (Location $location): int => $retention->removeConnectedContent($location));
            $this->warn("Removed {$removed} connected review(s) from {$disconnected->count()} disconnected location(s).");
        } else {
            $this->info('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }
}
