<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Jobs\Greplio\ProcessMarketingWebhookJob;
use App\Services\Greplio\Marketing\MarketingWebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * bundle.social webhook receiver for Greplio corporate marketing.
 *
 * Signature-verified, replay-safe and queued. Never trusts webhook metadata
 * as a publishing trigger on its own.
 */
class MarketingBundleSocialWebhookController extends Controller
{
    public function __invoke(Request $request, MarketingWebhookSignature $signature): JsonResponse
    {
        $raw = $request->getContent();
        $signatureHeader = $request->header('x-signature');

        if (! $signature->verify($raw, $signatureHeader)) {
            Log::warning('greplio.marketing.webhook_signature_rejected', [
                'has_signature' => filled($signatureHeader),
                'secret_configured' => $signature->isConfigured(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload) || blank($payload['type'] ?? null)) {
            return response()->json(['message' => 'Invalid payload.'], 422);
        }

        ProcessMarketingWebhookJob::dispatch($payload, true);

        return response()->json(['message' => 'Accepted.'], 200);
    }
}
