<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\Pages\ViewGreplioAlert;
use App\Filament\Dashboard\Resources\GreplioAlerts\Schemas\GreplioAlertInfolist;
use App\Models\GreplioAlert;
use App\Models\Location;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use stdClass;

class GreplioAlertResourceTest extends FeatureTest
{
    public function test_metadata_formatter_handles_null_and_blank_string(): void
    {
        $this->assertSame('-', GreplioAlertInfolist::formatMetadataState(null));
        $this->assertSame('-', GreplioAlertInfolist::formatMetadataState(''));
        $this->assertSame('-', GreplioAlertInfolist::formatMetadataState('   '));
    }

    public function test_metadata_formatter_handles_arrays_objects_and_json_strings(): void
    {
        $object = new stdClass;
        $object->source = 'sync';
        $object->risk_score = 72;

        $arrayOutput = GreplioAlertInfolist::formatMetadataState([
            'source' => 'sync',
            'risk_score' => 72,
        ]);
        $objectOutput = GreplioAlertInfolist::formatMetadataState($object);
        $jsonOutput = GreplioAlertInfolist::formatMetadataState('{"source":"sync","risk_score":72}');

        foreach ([$arrayOutput, $objectOutput, $jsonOutput] as $output) {
            $this->assertStringContainsString('"source": "sync"', $output);
            $this->assertStringContainsString('"risk_score": 72', $output);
        }
    }

    public function test_metadata_formatter_handles_plain_malformed_and_scalar_values(): void
    {
        $this->assertSame('plain note', GreplioAlertInfolist::formatMetadataState('plain note'));
        $this->assertSame('{"broken":', GreplioAlertInfolist::formatMetadataState('{"broken":'));
        $this->assertSame('42', GreplioAlertInfolist::formatMetadataState(42));
        $this->assertSame('3.14', GreplioAlertInfolist::formatMetadataState(3.14));
        $this->assertSame('true', GreplioAlertInfolist::formatMetadataState(true));
        $this->assertSame('false', GreplioAlertInfolist::formatMetadataState(false));
    }

    public function test_metadata_formatter_redacts_sensitive_values(): void
    {
        $output = GreplioAlertInfolist::formatMetadataState([
            'authorization' => 'Bearer secret',
            'auth' => 'basic-secret',
            'password' => 'secret-password',
            'token' => 'secret-token',
            'secret' => 'secret-value',
            'cookie' => 'session-cookie',
            'csrf' => 'csrf-token',
            'session' => 'session-token',
            'api_key' => 'secret-api-key',
            'apiKey' => 'secret-camel-key',
            'access_token' => 'secret-access-token',
            'refresh_token' => 'secret-refresh-token',
            'webhook_token' => 'secret-webhook-token',
            'nested' => [
                'token' => 'nested-secret',
            ],
            'url' => 'https://example.test/path?token=url-token&api_key=url-key&access_token=url-access&safe=1',
        ]);

        $this->assertStringContainsString('"authorization": "[redacted]"', $output);
        $this->assertStringContainsString('"apiKey": "[redacted]"', $output);
        $this->assertStringContainsString('"token": "[redacted]"', $output);
        $this->assertStringContainsString('"webhook_token": "[redacted]"', $output);
        $this->assertStringContainsString('token=[redacted]', $output);
        $this->assertStringContainsString('api_key=[redacted]', $output);
        $this->assertStringContainsString('access_token=[redacted]', $output);
        $this->assertStringNotContainsString('secret-password', $output);
        $this->assertStringNotContainsString('secret-webhook-token', $output);
        $this->assertStringNotContainsString('url-token', $output);
    }

    public function test_alert_view_page_renders_for_tenant_owned_alert_with_scalar_metadata(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $alert = $this->createAlertForTenant($tenant);

        DB::table('greplio_alerts')
            ->where('id', $alert->id)
            ->update(['metadata' => '38']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ViewGreplioAlert::class, ['record' => $alert->id])
            ->assertOk()
            ->assertSee('38');
    }

    public function test_alert_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $tenantAAlert = $this->createAlertForTenant($tenantA);
        $tenantBAlert = $this->createAlertForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $alertIds = GreplioAlertResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($alertIds->contains($tenantAAlert->id));
        $this->assertFalse($alertIds->contains($tenantBAlert->id));
    }

    private function createAlertForTenant($tenant): GreplioAlert
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::CUSTOM,
            'title' => 'Metadata check alert',
            'message' => 'Metadata rendering should be safe.',
        ]);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
