<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\SocialWebhookEventStatus;
use App\Jobs\Greplio\ProcessSocialWebhookEventJob;
use App\Models\SocialWebhookEvent;
use App\Models\SocialWorkspace;
use Illuminate\Http\Request;

class SocialWebhookService
{
    public function __construct(private readonly BundleSocialClientInterface $client) {}

    public function handle(Request $request): SocialWebhookEvent
    {
        $rawPayload = $request->getContent();
        $signature = (string) $request->header('x-signature', '');

        if (! $this->client->verifyWebhookSignature($rawPayload, $signature)) {
            abort(401, 'Invalid webhook signature.');
        }

        $payload = $request->json()->all() ?: [];
        $type = (string) ($payload['type'] ?? '');
        $data = $payload['data'] ?? [];
        $objectId = (string) ($data['id'] ?? $data['postId'] ?? $data['socialAccountId'] ?? '');
        $teamId = (string) ($data['teamId'] ?? '');
        $dedupeKey = hash('sha256', implode(':', [$type, $objectId, $teamId]));

        $event = SocialWebhookEvent::query()->firstOrCreate(
            ['dedupe_key' => $dedupeKey],
            [
                'event_type' => $type,
                'provider_team_id' => $teamId,
                'provider_object_id' => $objectId,
                'payload' => $payload,
                'status' => SocialWebhookEventStatus::RECEIVED,
                'received_at' => now(),
            ],
        );

        if ($event->wasRecentlyCreated && $this->isRelevant($type)) {
            dispatch(new ProcessSocialWebhookEventJob($event));
        }

        return $event;
    }

    public function process(SocialWebhookEvent $event): void
    {
        if ($event->status === SocialWebhookEventStatus::PROCESSED) {
            return;
        }

        $event->update(['status' => SocialWebhookEventStatus::PROCESSING]);

        try {
            $workspace = SocialWorkspace::query()
                ->where('external_team_id', $event->provider_team_id)
                ->first();

            if ($workspace !== null) {
                app(SocialConnectionService::class)->reconcileWorkspace($workspace);
            }

            $event->update([
                'status' => SocialWebhookEventStatus::PROCESSED,
                'processed_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            $event->update([
                'status' => SocialWebhookEventStatus::FAILED,
                'error_message' => $exception->getMessage(),
            ]);
        }
    }

    private function isRelevant(string $type): bool
    {
        return in_array($type, [
            'social-account.created',
            'social-account.updated',
            'social-account.deleted',
            'team.updated',
            'team.deleted',
        ], true);
    }
}
