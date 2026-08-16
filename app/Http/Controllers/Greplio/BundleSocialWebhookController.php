<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Services\Greplio\BundleSocial\SocialWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BundleSocialWebhookController extends Controller
{
    public function __invoke(Request $request, SocialWebhookService $service): JsonResponse
    {
        $event = $service->handle($request);

        return response()->json([
            'received' => true,
            'event_id' => $event->id,
        ]);
    }
}
