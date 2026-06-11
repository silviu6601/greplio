<?php

namespace Tests\Feature;

use App\Constants\SubscriptionStatus;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\TenantCreationService;
use Illuminate\Support\Facades\Artisan;

class GreplioTenantAccessAuditCommandTest extends FeatureTest
{
    public function test_command_reports_owner_access_and_core_resources_safely(): void
    {
        config()->set('services.lemon_squeezy.api_key', 'secret-token');
        $email = 'tomtoe6600+'.uniqid().'@gmail.com';
        $owner = $this->createUser(attributes: [
            'email' => $email,
            'is_admin' => false,
        ]);
        $tenant = app(TenantCreationService::class)->createTenant($owner);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->subscribeTenant($tenant, $owner);

        Artisan::call('greplio:tenant-access-audit', [
            '--email' => $email,
            '--tenant' => $tenant->uuid,
            '--json' => true,
        ]);

        $output = Artisan::output();
        $payload = json_decode($output, true);

        $this->assertIsArray($payload);
        $this->assertTrue($payload['user_exists']);
        $this->assertTrue($payload['tenant_exists']);
        $this->assertTrue($payload['belongs_to_tenant']);
        $this->assertTrue($payload['is_tenant_owner_admin_hq_admin']);
        $this->assertFalse($payload['is_app_admin_reference_only']);
        $this->assertTrue($payload['resources']['locations']['visible_authorized']);
        $this->assertTrue($payload['resources']['reviews']['visible_authorized']);
        $this->assertTrue($payload['resources']['ai_replies']['visible_authorized']);
        $this->assertTrue($payload['resources']['risky_alerts']['visible_authorized']);
        $this->assertTrue($payload['resources']['qr_assets']['visible_authorized']);
        $this->assertTrue($payload['resources']['brand_voice']['visible_authorized']);
        $this->assertTrue($payload['resources']['staff_tasks']['visible_authorized']);
        $this->assertTrue($payload['resources']['google_profile_local_seo']['visible_authorized']);
        $this->assertTrue($payload['resources']['hq_reports']['visible_authorized']);
        $this->assertStringNotContainsString('secret-token', $output);
    }

    public function test_command_fails_safely_for_missing_user(): void
    {
        Artisan::call('greplio:tenant-access-audit', [
            '--email' => 'missing@example.com',
            '--json' => true,
        ]);

        $payload = json_decode(Artisan::output(), true);

        $this->assertFalse($payload['user_exists']);
        $this->assertFalse($payload['tenant_exists']);
    }

    private function subscribeTenant($tenant, $user): void
    {
        $product = Product::factory()->create([
            'name' => 'Greplio Starter '.$tenant->id,
            'slug' => 'greplio-starter-audit-'.$tenant->id,
        ]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
    }
}
