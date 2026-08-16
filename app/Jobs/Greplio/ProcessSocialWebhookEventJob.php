<?php

namespace App\Jobs\Greplio;

use App\Models\SocialWebhookEvent;
use App\Services\Greplio\BundleSocial\SocialWebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessSocialWebhookEventJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public SocialWebhookEvent $event) {}

    /**
     * Execute the job.
     */
    public function handle(SocialWebhookService $service): void
    {
        $service->process($this->event);
    }
}
