<?php

namespace App\Http\Controllers\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioNotification;
use App\Http\Controllers\Controller;
use App\Jobs\Greplio\GreplioNtfyNotificationJob;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioNtfySubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioNotificationPolicyService;
use App\Services\Greplio\Ntfy\GreplioNtfyHealthService;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

class NtfyMobileAppController extends Controller
{
    public function __construct(
        private GreplioNtfyProvisioningService $provisioning,
        private GreplioNtfyHealthService $health,
    ) {}

    public function state(Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $subscription = $this->provisioning->activeForUser($user);
        $configured = $this->provisioning->configured();

        return response()->json([
            'ok' => true,
            'configured' => $configured,
            'server_reachable' => $configured ? $this->health->reachable() : false,
            'connected' => $subscription !== null,
            'status' => $this->customerStatus($subscription, $configured),
            'display_base_url' => (string) config('services.greplio.ntfy.display_base_url', ''),
            'last_success_at' => $subscription?->last_success_at !== null ? Carbon::parse($subscription->last_success_at)->toIso8601String() : null,
            'last_tested_at' => $subscription?->last_tested_at !== null ? Carbon::parse($subscription->last_tested_at)->toIso8601String() : null,
            'categories' => $this->categoryStates($tenant, $user),
        ]);
    }

    public function setup(Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $this->requireConfigured();

        if ($this->provisioning->activeForUser($user) !== null) {
            return response()->json(['ok' => false, 'error' => 'already_connected'], 409);
        }

        try {
            $result = $this->provisioning->provision($user);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => 'provisioning_failed'], 502);
        }

        $this->applySetupDefaults($tenant, $user);
        $credentials = $result['credentials'];

        return response()->json([
            'ok' => true,
            'connected' => true,
            'display_base_url' => (string) config('services.greplio.ntfy.display_base_url', ''),
            'server_hint' => $this->serverHint(),
            'credentials' => [
                'username' => $credentials['username'],
                'password' => $credentials['password'],
            ],
            'topic_label' => __('Your private Greplio topic'),
            'topic_name' => $result['subscription']->topic,
        ]);
    }

    public function rotate(Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $this->requireConfigured();

        try {
            $result = $this->provisioning->rotate($user);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => 'rotation_failed'], 502);
        }

        return response()->json([
            'ok' => true,
            'connected' => true,
            'display_base_url' => (string) config('services.greplio.ntfy.display_base_url', ''),
            'server_hint' => $this->serverHint(),
            'credentials' => [
                'username' => $result['credentials']['username'],
                'password' => $result['credentials']['password'],
            ],
            'topic_name' => $result['subscription']->topic,
        ]);
    }

    public function disconnect(Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $this->requireConfigured();

        return $this->provisioning->disconnect($user)
            ? response()->json(['ok' => true])
            : response()->json(['ok' => false, 'error' => 'disconnect_failed'], 502);
    }

    public function preference(Request $request, Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $data = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', CustomerNotificationCategory::CATEGORIES)],
            'enabled' => ['required', 'boolean'],
        ]);

        AlertNotificationPreference::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'alert_type' => $data['category'],
        ], [
            'enabled' => (bool) $data['enabled'],
        ]);

        return response()->json(['ok' => true, 'categories' => $this->categoryStates($tenant, $user)]);
    }

    public function test(Request $request, Tenant $tenant): JsonResponse
    {
        $user = $this->userFor($tenant);
        $subscription = $this->provisioning->activeForUser($user);
        $this->requireConfigured();

        if ($subscription === null) {
            return response()->json(['ok' => false, 'error' => 'not_connected'], 409);
        }

        $maxPerHour = max(1, (int) config('services.greplio.ntfy.max_test_per_hour', 5));
        $recent = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.is_test')) = '1'")
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($recent >= $maxPerHour) {
            return response()->json(['ok' => false, 'error' => 'rate_limited'], 429);
        }

        $title = 'Greplio test — mobile notifications are working.';
        $message = 'This is a Greplio test message. Mobile notifications are working.';
        $actionUrl = rtrim((string) config('app.url', 'https://dev.greplio.com'), '/')
            .'/dashboard/'.$tenant->uuid.'/alert-notification-preferences';

        $delivery = AlertNotificationDelivery::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'status' => AlertNotificationDeliveryStatus::PENDING,
            'metadata' => [
                'event_type' => 'mobile_app_test',
                'category' => GreplioNotification::CATEGORY_CONNECTION_SETUP,
                'severity' => GreplioNotification::SEVERITY_INFORMATIONAL,
                'title' => $title,
                'message' => $message,
                'location_id' => null,
                'dedupe_key' => 'ntfy-mobile-test-'.$user->id.'-'.Str::uuid(),
                'action_url' => $actionUrl,
                'is_test' => '1',
                'failure_category' => null,
                'retry_count' => 0,
            ],
        ]);

        $subscription->update(['last_tested_at' => now()]);
        GreplioNtfyNotificationJob::dispatch((int) $delivery->id)->onQueue('default');

        return response()->json(['ok' => true, 'delivery_id' => $delivery->id]);
    }

    public function health(Tenant $tenant): JsonResponse
    {
        $this->userFor($tenant);

        return response()->json(['ok' => true, 'reachable' => $this->health->refresh()]);
    }

    private function requireConfigured(): void
    {
        if (! $this->provisioning->configured()) {
            abort(503, 'Mobile app notifications are not configured.');
        }
    }

    private function userFor(Tenant $tenant)
    {
        $user = request()->user();
        if ($user === null || ! $user->canAccessTenant($tenant)) {
            abort(403);
        }

        return $user;
    }

    /**
     * @return array<int, array{key:string, label:string, enabled:bool}>
     */
    private function categoryStates(Tenant $tenant, User $user): array
    {
        $core = app(GreplioNotificationCoreService::class);

        return collect(CustomerNotificationCategory::CATEGORIES)->map(fn (string $category): array => [
            'key' => $category,
            'label' => CustomerNotificationCategory::label($category),
            'enabled' => $this->customerCategoryEnabled($tenant, $user, $category, $core),
        ])->all();
    }

    private function applySetupDefaults(Tenant $tenant, User $user): void
    {
        $policy = app(GreplioNotificationPolicyService::class);

        foreach (CustomerNotificationCategory::CATEGORIES as $category) {
            $hasUserRow = AlertNotificationPreference::query()
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $user->id)
                ->where('channel', AlertNotificationChannel::NTFY)
                ->where('alert_type', $category)
                ->exists();

            if (! $hasUserRow) {
                AlertNotificationPreference::query()->create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $user->id,
                    'channel' => AlertNotificationChannel::NTFY,
                    'alert_type' => $category,
                    'enabled' => $policy->ntfySetupDefault($this->engineCategory($category)),
                ]);
            }
        }
    }

    /**
     * The mobile toggle is the customer's own choice; fall back to the engine
     * default when the person has never touched it.
     */
    private function customerCategoryEnabled(Tenant $tenant, User $user, string $category, GreplioNotificationCoreService $core): bool
    {
        $row = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->where('alert_type', $category)
            ->first();

        if ($row !== null) {
            return (bool) $row->enabled;
        }

        return $core->ntfyAllowed($tenant, $user, $this->engineCategory($category));
    }

    /** The engine category this customer category is delivered under. */
    private function engineCategory(string $customerCategory): string
    {
        $engine = array_search($customerCategory, CustomerNotificationCategory::NOTIFICATION_CATEGORY_MAP, true);

        return is_string($engine) ? $engine : GreplioNotification::CATEGORY_OPERATIONS;
    }

    private function customerStatus(?GreplioNtfySubscription $subscription, bool $configured): string
    {
        if (! $configured) {
            return 'server_unavailable';
        }
        if ($subscription !== null) {
            return 'connected';
        }

        return 'not_connected';
    }

    private function serverHint(): string
    {
        return __('Greplio’s notification server address is provided once public access is enabled for your workspace.');
    }
}
