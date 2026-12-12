<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Jobs\ExecuteApprovedProfileChange;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ProfileProposalService;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery\MockInterface;

class ProfileWorkspaceTest extends FeatureTest
{
    /** @var array<string, mixed> */
    private array $google = [];

    private Location $location;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config()->set('services.profile_optimization.public_write_enabled', false);

        $tenant = $this->createTenant();
        $this->owner = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $this->owner, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $this->location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Lone Star Smiles',
            'bundle_team_id' => 'fixture-team-'.uniqid(),
            'google_account_id' => 'fixture',
            'google_location_id' => 'accounts/1/locations/'.uniqid(),
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($this->owner, $this->location, LocationAccessLevel::MANAGER);
        $this->google = [
            'business_name' => 'Lone Star Smiles',
            'description' => null,
            'website' => 'https://example.com',
            'primary_phone' => '+15125550100',
            'address' => ['regionCode' => 'US'],
            'primary_category' => ['name' => 'categories/gcid:dentist', 'displayName' => 'Dentist'],
            'secondary_categories' => [],
            'regular_hours' => ['periods' => []],
            'special_hours' => null,
            'service_items' => [],
            'current_attributes' => [],
            'available_attributes' => [['parent' => 'attributes/has_wheelchair_accessible_entrance', 'valueType' => 'BOOL', 'displayName' => 'Wheelchair accessible entrance', 'groupDisplayName' => 'Accessibility']],
            'media_count' => 0,
            'media_items' => [],
            'place_actions' => [],
        ];
        $this->snapshot();
        $assessment = BusinessAssessment::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $this->location->id]);
        BusinessGrowthPlan::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $this->location->id, 'business_assessment_id' => $assessment->id, 'status' => 'active']);
        ProfileAudit::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $this->location->id, 'status' => 'completed']);
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('refresh')->andReturnUsing(fn (): ProfileSnapshot => $this->location->fresh()->isGoogleConnected()
                ? $this->snapshot()
                : throw new ProfileOptimizationException('location_disconnected', 'The Google business is not connected.'));
        });
    }

    public function test_the_page_shows_every_area_and_the_owner_can_propose_and_approve(): void
    {
        $page = Livewire::test(ProfileOptimization::class, ['location' => $this->location->id]);

        foreach (ProfileOpportunityService::AREAS as $area) {
            $page->assertSee($area['label']);
        }

        $page->call('edit', 'description')
            ->set('input.text', 'Family dentist in Austin offering check-ups and cleanings.')
            ->call('saveProposal')
            ->assertHasNoErrors()
            ->assertSee('Family dentist in Austin offering check-ups and cleanings.')
            ->assertSee('Ready for your approval');
        $action = $this->action('update_profile_description');
        $card = $this->card('description');
        $page->call('approve', $action->id, $card['fingerprint'])->assertSee('Approved, not yet on Google');

        $this->assertSame('approved', $action->fresh()->status);
        $this->assertSame('customer_confirmed', BusinessFact::query()->whereBelongsTo($this->location)->where('key', 'business_description')->current()->first()->source_type);
        Queue::assertNotPushed(ExecuteApprovedProfileChange::class);
    }

    public function test_editing_invalidates_the_approval_and_an_old_screen_cannot_approve(): void
    {
        $first = $this->propose('phone', ['text' => '+1 (512) 555-0111']);
        $shown = $this->card('phone')['fingerprint'];
        $this->proposals()->approve($this->location, $this->owner, $first->id, $shown);
        $edited = $this->propose('phone', ['text' => '+1 512 555 0122']);

        $this->assertSame($first->id, $edited->id);
        $this->assertSame(['awaiting_approval', 2, null], [$edited->status, $edited->proposal_version, $edited->authorization_fingerprint]);
        $this->expectException(ValidationException::class);
        $this->proposals()->approve($this->location, $this->owner, $edited->id, $shown);
    }

    public function test_a_change_on_google_after_preparation_blocks_the_approval(): void
    {
        $action = $this->propose('website', ['text' => 'https://lonestarsmiles.example']);
        $this->google['website'] = 'https://changed-by-someone.example';

        $result = $this->proposals()->approve($this->location, $this->owner, $action->id, $this->card('website')['fingerprint']);

        $this->assertSame(['needs_confirmation', 'stale_proposal'], [$result->status, $result->failure_code]);
    }

    public function test_declining_and_a_disconnected_profile_change_nothing(): void
    {
        $action = $this->propose('website', ['text' => 'https://lonestarsmiles.example']);
        $this->proposals()->decline($this->location, $this->owner, $action->id);
        $this->assertSame('declined', $action->fresh()->status);

        $again = $this->propose('website', ['text' => 'https://lonestarsmiles.example']);
        $this->location->forceFill(['google_connection_status' => 'disconnected'])->save();
        $result = $this->proposals()->approve($this->location->fresh(), $this->owner, $again->id, $this->card('website')['fingerprint']);

        $this->assertSame('current_value_unavailable', $result->failure_code);
        Queue::assertNotPushed(ExecuteApprovedProfileChange::class);
    }

    public function test_an_approved_change_is_queued_once_and_verified_only_by_read_back(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessHours')->once()->andReturnUsing(function (string $team, array $fields, array $hours): array {
                $this->google['special_hours'] = $hours['specialHours'];

                return [];
            });
        });
        $date = now()->addMonth()->format('Y-m-d');
        $action = $this->propose('special_hours', ['date' => $date, 'closed' => true]);
        $this->proposals()->approve($this->location, $this->owner, $action->id, $this->card('special_hours')['fingerprint']);

        Queue::assertPushed(ExecuteApprovedProfileChange::class, 1);
        $done = app(ProfileChangeExecutionService::class)->execute($action->fresh());

        $this->assertSame('applied_verified', $done->execution_status);
        $this->assertSame('verified', $this->card('special_hours')['state']);
    }

    public function test_an_unshown_result_is_pending_and_a_provider_error_is_a_failure(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createGoogleBusinessPlaceActionLink')->once()->andReturn([]);
            $mock->shouldReceive('updateGoogleBusinessLocation')->once()->andThrow(new BundleSocialException(500, 'Google connection could not be completed.'));
        });
        $link = $this->approved('links', ['text' => 'https://example.com/book', 'type' => 'APPOINTMENT']);
        $website = $this->approved('website', ['text' => 'https://lonestarsmiles.example']);
        $execution = app(ProfileChangeExecutionService::class);

        $this->assertSame('submitted_awaiting_google_review', $execution->execute($link)->execution_status);
        $failed = $execution->execute($website);
        $this->assertSame(['failed', 'reconciliation_required'], [$failed->status, $failed->failure_code]);
    }

    public function test_a_photo_is_uploaded_published_and_found_again(): void
    {
        Storage::fake('local');
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadFile')->once()->andReturn(['id' => 'upload-1']);
            $mock->shouldReceive('createGoogleBusinessMedia')->once()->andReturnUsing(function (): array {
                $this->google['media_items'] = [['name' => 'media/1']];
                $this->google['media_count'] = 1;

                return ['name' => 'media/1'];
            });
        });
        $action = $this->proposals()->propose($this->location, $this->owner, 'photos', ['category' => 'EXTERIOR', 'authentic' => true], UploadedFile::fake()->image('front.jpg', 800, 600)->size(200));
        $this->proposals()->approve($this->location, $this->owner, $action->id, $this->card('photos')['fingerprint']);

        $this->assertSame('applied_verified', app(ProfileChangeExecutionService::class)->execute($action->fresh())->execution_status);
    }

    public function test_an_accessibility_answer_is_verified_against_the_attribute_list(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessAttributes')->once()->andReturnUsing(function (string $team, array $attributes): array {
                $this->google['current_attributes'] = [['name' => 'attributes/has_restroom', 'values' => [true]], ...$attributes];

                return [];
            });
        });
        $action = $this->approved('accessibility', ['attribute' => 'attributes/has_wheelchair_accessible_entrance', 'answer' => 'yes']);

        $this->assertSame('applied_verified', app(ProfileChangeExecutionService::class)->execute($action)->execution_status);
    }

    public function test_unsupported_operations_invalid_values_and_other_tenants_are_refused(): void
    {
        $this->assertSame('unavailable', $this->card('services')['state']);
        $this->assertSame('manual', $this->card('products')['state']);
        $this->assertArrayNotHasKey('publish_business_photo', app(BusinessActionRegistry::class)->all());

        foreach ([['phone', ['text' => 'call us']], ['regular_hours', ['hours' => ['MONDAY' => ['open' => '09:00']]]], ['products', ['text' => 'x']]] as [$area, $input]) {
            try {
                $this->propose($area, $input);
                $this->fail($area.' accepted an invalid value.');
            } catch (ValidationException) {
            }
        }

        $action = $this->propose('website', ['text' => 'https://lonestarsmiles.example']);
        $other = $this->createUser($this->createTenant());

        try {
            $this->proposals()->approve($this->location, $other, $action->id, 'x');
            $this->fail('Another tenant approved the change.');
        } catch (AuthorizationException) {
        }

        $elsewhere = Location::factory()->create(['tenant_id' => $this->location->tenant_id]);
        app(LocationAccessService::class)->assign($this->owner, $elsewhere, LocationAccessLevel::MANAGER);
        $this->expectException(ModelNotFoundException::class);
        $this->proposals()->approve($elsewhere, $this->owner, $action->id, 'x');
    }

    public function test_the_hours_form_keeps_current_days_and_unchanged_values_are_not_offered(): void
    {
        $this->google['regular_hours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 8], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        $this->snapshot();

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'regular_hours')
            ->assertSet('input.hours.MONDAY', ['open' => '08:00', 'close' => '17:00'])
            ->call('saveProposal')
            ->assertHasErrors('proposal')
            ->set('input.hours.SATURDAY', ['open' => '09:00', 'close' => '13:00'])
            ->call('saveProposal')
            ->assertHasNoErrors();

        $this->assertSame(['MONDAY', 'SATURDAY'], array_column($this->action('update_regular_hours')->proposed_value['periods'], 'openDay'));

        $this->google['regular_hours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => '08:00'], ['openDay' => 'MONDAY', 'openTime' => '14:00']]];
        $this->snapshot();
        $this->assertFalse($this->card('regular_hours')['can_edit']);
    }

    public function test_a_drafted_description_only_fills_the_box(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult('deepseek', 'deepseek-flash', 'chat_completions', '{}', ['description' => 'We are a dentist in Austin.'], inputTokens: 10, outputTokens: 10));
        });

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'description')
            ->call('draftDescription')
            ->assertHasErrors('proposal')
            ->set('input.text', 'Family dentist, check-ups and cleanings, evening visits.')
            ->call('draftDescription')
            ->assertHasNoErrors()
            ->assertSet('input.text', 'We are a dentist in Austin.');

        $this->assertSame(0, BusinessAction::query()->whereBelongsTo($this->location)->count());
    }

    private function snapshot(): ProfileSnapshot
    {
        return ProfileSnapshot::factory()->create([
            'tenant_id' => $this->location->tenant_id,
            'location_id' => $this->location->id,
            'provider' => 'bundle_social',
            'normalized' => $this->google,
            'capability_matrix' => ['description' => 'not_set', 'special_hours' => 'not_set', 'website' => 'available', 'primary_phone' => 'available', 'primary_category' => 'available', 'regular_hours' => 'available', 'available_attributes' => 'available', 'place_actions' => 'available', 'media' => 'available', 'service_list_editable' => 'unsupported'],
            'expires_at' => now()->addDay(),
            'captured_at' => now(),
        ]);
    }

    private function proposals(): ProfileProposalService
    {
        return app(ProfileProposalService::class);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function propose(string $area, array $input): BusinessAction
    {
        return $this->proposals()->propose($this->location, $this->owner, $area, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function approved(string $area, array $input): BusinessAction
    {
        $action = $this->propose($area, $input);

        return $this->proposals()->approve($this->location, $this->owner, $action->id, $this->card($area)['fingerprint']);
    }

    /**
     * @return array<string, mixed>
     */
    private function card(string $key): array
    {
        return app(ProfileOpportunityService::class)->cards($this->location->fresh())->firstWhere('key', $key);
    }

    private function action(string $registryKey): BusinessAction
    {
        return BusinessAction::query()->whereBelongsTo($this->location)->where('registry_key', $registryKey)->latest('id')->firstOrFail();
    }
}
