<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioWebPushPlatformService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebPushSubscriptionController extends Controller
{
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'max:1000'],
            'p256dh' => ['required', 'string', 'max:500'],
            'auth' => ['required', 'string', 'max:500'],
            'content_encoding' => ['nullable', 'string', 'max:20'],
            'device_label' => ['nullable', 'string', 'max:120'],
            'browser_family' => ['nullable', 'string', 'max:60'],
            'platform' => ['nullable', 'string', 'max:60'],
        ]);
        $user = $request->user();
        $endpoint = (string) $data['endpoint'];
        $hash = hash('sha256', $endpoint);

        $subscription = UserPushSubscription::query()->updateOrCreate(
            ['user_id' => $user->id, 'endpoint_hash' => $hash],
            [
                'endpoint' => $endpoint,
                'p256dh' => (string) $data['p256dh'],
                'auth_secret' => (string) $data['auth'],
                'content_encoding' => $data['content_encoding'] ?? 'aes128gcm',
                'device_label' => $data['device_label'] ?? null,
                'browser_family' => $data['browser_family'] ?? null,
                'platform' => $data['platform'] ?? null,
                'last_seen_at' => now(),
                'revoked_at' => null,
                'failure_reason' => null,
            ],
        );

        return response()->json(['ok' => true, 'id' => $subscription->id]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        UserPushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', hash('sha256', (string) $data['endpoint']))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'failure_reason' => 'user_disabled']);

        return response()->json(['ok' => true]);
    }

    public function state(Request $request): JsonResponse
    {
        $active = UserPushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('revoked_at')
            ->count();

        $platform = app(GreplioWebPushPlatformService::class)->state([
            'browser' => (string) $request->header('x-browser-family', ''),
            'platform' => (string) $request->header('x-platform', ''),
            'standalone' => filter_var($request->header('x-standalone', 'false'), FILTER_VALIDATE_BOOL),
            'permission' => (string) $request->header('x-permission', 'default'),
            'subscribed' => $active > 0,
        ]);

        return response()->json([
            'ok' => true,
            'vapid_public_key' => config('services.greplio.web_push.public_key'),
            'active_devices' => $active,
            'platform_state' => $platform,
            'ios_home_screen_guidance_required' => $platform === GreplioWebPushPlatformService::IOS_HOME_SCREEN_REQUIRED,
        ]);
    }
}
