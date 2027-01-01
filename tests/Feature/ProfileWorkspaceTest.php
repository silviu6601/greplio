<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Jobs\ExecuteApprovedProfileChange;
use App\Models\AiExecution;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\GoogleCategoryLabel;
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
use App\Services\ProfileOptimization\DescriptionPreparationService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ProfileProposalService;
use App\Services\ProfileOptimization\ProfileQuestionService;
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
            $mock->shouldReceive('isConfigured')->andReturn(false);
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
            $mock->shouldReceive('isConfigured')->andReturn(false);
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
            $mock->shouldReceive('isConfigured')->andReturn(false);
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
            $mock->shouldReceive('isConfigured')->andReturn(false);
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

        foreach ([['phone', ['text' => 'call us']], ['regular_hours', ['hours' => ['MONDAY' => ['open' => '09:00']]]], ['address', ['text' => 'x']]] as [$area, $input]) {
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

    public function test_an_owner_answer_becomes_a_fact_and_an_exact_change_that_read_back_verifies(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldReceive('updateGoogleBusinessAttributes')->once()->andReturnUsing(function (string $team, array $attributes): array {
                $this->google['current_attributes'] = $attributes;

                return [];
            });
        });
        $key = 'attribute:attributes/has_wheelchair_accessible_entrance';
        $page = Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->assertSee('What I need from you')
            ->assertSee('Is this true for your business: Wheelchair accessible entrance?')
            ->call('answer', $key, 'yes')
            ->assertHasNoErrors()
            ->assertDontSee('Is this true for your business')
            ->assertSee('Ready for your approval');
        $this->assertSame('yes', $this->fact('answer:'.$key)->value['value']);
        $action = $this->action('update_verified_attribute');
        $page->call('approve', $action->id, $this->card('accessibility')['fingerprint']);
        app(ProfileChangeExecutionService::class)->execute($action->fresh());

        $this->assertSame('verified', $this->card('accessibility')['state']);
    }

    public function test_a_confirmed_value_is_not_asked_again_until_google_shows_something_else(): void
    {
        $asked = fn (): bool => app(ProfileQuestionService::class)->questions($this->location->fresh())->contains('key', 'confirm:phone');
        $this->assertTrue($asked());

        app(ProfileQuestionService::class)->answer($this->location, $this->owner, 'confirm:phone', 'yes');

        $this->assertFalse($asked());
        $this->assertSame('+15125550100', $this->fact('primary_phone')->value['value']);
        $this->google['primary_phone'] = '+15125550199';
        $this->snapshot();
        $this->assertTrue($asked());
    }

    public function test_primary_and_additional_category_editors_open_without_an_undefined_variable(): void
    {
        $this->snapshot(['primary_category' => 'available']);
        $page = Livewire::test(ProfileOptimization::class, ['location' => $this->location->id]);

        $page->call('edit', 'primary_category')
            ->assertHasNoErrors()
            ->assertSet('editing', 'primary_category')
            ->assertSet('categoryChoices', ['categories/gcid:dentist' => 'Dentist']);

        $page->call('edit', 'additional_categories')
            ->assertHasNoErrors()
            ->assertSet('editing', 'additional_categories')
            ->assertSet('categoryChoices', []);
    }

    public function test_category_editor_uses_the_same_localized_label_as_the_table(): void
    {
        GoogleCategoryLabel::query()->create([
            'canonical_id' => 'categories/gcid:dentist',
            'region' => 'US',
            'language' => 'en',
            'localized_label' => 'Dentist (localized)',
            'source' => 'test',
            'observed_at' => now(),
        ]);

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'primary_category')
            ->assertSet('categoryChoices', ['categories/gcid:dentist' => 'Dentist (localized)']);
    }

    public function test_cancelling_a_category_edit_leaves_the_original_state_unchanged(): void
    {
        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'primary_category')
            ->assertSet('editing', 'primary_category')
            ->call('cancelEdit')
            ->assertSet('editing', null)
            ->assertSet('categoryChoices', []);
    }

    public function test_selected_category_identifier_is_revalidated_server_side(): void
    {
        $this->snapshot(['primary_category' => 'available']);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldReceive('getGoogleBusinessAvailableCategories')->once()->andReturn([
                'categories' => [['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic']],
            ]);
        });

        $action = $this->propose('primary_category', [
            'categories' => [['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic']],
        ]);

        $this->assertSame('categories/gcid:dental_clinic', data_get($action->proposed_value, 'name'));
    }

    public function test_nonexistent_category_identifier_is_rejected(): void
    {
        $this->snapshot(['primary_category' => 'available']);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldReceive('getGoogleBusinessAvailableCategories')->once()->andReturn(['categories' => []]);
        });

        $this->expectException(ValidationException::class);

        $this->propose('primary_category', [
            'categories' => [['name' => 'categories/gcid:does_not_exist', 'displayName' => 'Does not exist']],
        ]);
    }

    public function test_only_someone_who_manages_the_location_can_answer(): void
    {
        $this->expectException(AuthorizationException::class);
        app(ProfileQuestionService::class)->answer($this->location, $this->createUser($this->createTenant()), 'confirm:phone', 'yes');
    }

    public function test_an_approval_is_withdrawn_when_google_changes_but_not_for_another_attribute(): void
    {
        $website = $this->approved('website', ['text' => 'https://lonestarsmiles.example']);
        $attribute = $this->approved('accessibility', ['attribute' => 'attributes/has_wheelchair_accessible_entrance', 'answer' => 'yes']);
        $this->google['website'] = 'https://changed-by-someone.example';
        $this->google['current_attributes'] = [['name' => 'attributes/has_restroom', 'values' => [true]]];
        $this->snapshot();

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])->assertSee('Please confirm again');

        $this->assertSame(['needs_confirmation', 'stale_proposal', null], [$website->fresh()->status, $website->fresh()->failure_code, $website->fresh()->authorization_fingerprint]);
        $this->assertSame('approved', $attribute->fresh()->status);
    }

    public function test_a_submitted_change_waits_for_google_and_is_verified_by_a_later_read(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldReceive('updateGoogleBusinessLocation')->twice()->andReturn([]);
        });
        $this->google['address'] = ['regionCode' => 'US', 'addressLines' => ['100 Congress Ave'], 'locality' => 'Austin', 'administrativeArea' => 'TX', 'postalCode' => '78701'];
        $this->snapshot();
        $action = $this->approved('address', ['text' => '200 Congress Ave', 'locality' => 'Austin', 'administrative_area' => 'TX', 'postal_code' => '78701']);

        $this->assertSame('submitted_awaiting_google_review', app(ProfileChangeExecutionService::class)->execute($action)->execution_status);
        $this->snapshot(['has_pending_edits' => 'available']);
        $this->assertSame('awaiting_google', $this->card('address')['state']);

        $this->google['address']['addressLines'] = ['200 Congress Ave'];
        app(ProfileChangeExecutionService::class)->reconcile($this->location->fresh(), $this->snapshot());
        $this->assertSame('verified', $this->card('address')['state']);
    }

    public function test_services_can_be_reworded_and_removed_and_untouched_ones_keep_googles_entry(): void
    {
        $kept = ['structuredServiceItem' => ['serviceTypeId' => 'job_type_id:teeth_cleaning']];
        $this->google['service_items'] = [$kept, ['freeFormServiceItem' => ['category' => 'categories/gcid:dentist', 'label' => ['displayName' => 'Whitening']]], ['freeFormServiceItem' => ['category' => 'categories/gcid:dentist', 'label' => ['displayName' => 'Braces']]]];
        $this->snapshot(['service_list_editable' => 'available']);

        $action = $this->propose('services', ['text' => "Teeth cleaning\nWhitening - In-chair whitening"]);

        $this->assertSame($kept, $action->proposed_value['serviceItems'][0]);
        $this->assertSame('In-chair whitening', $action->proposed_value['serviceItems'][1]['freeFormServiceItem']['label']['description']);
        $this->assertCount(2, $action->proposed_value['serviceItems']);
        $this->assertSame(['Braces'], $this->card('services')['removes']);
    }

    public function test_a_product_list_is_kept_for_the_owner_to_add_and_never_called_published(): void
    {
        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'products')
            ->set('input.text', "Electric toothbrush\nWhitening kit")
            ->call('saveProposal')
            ->assertHasNoErrors()
            ->assertSee('Prepared for you to add');

        $this->assertSame(['Electric toothbrush', 'Whitening kit'], $this->card('products')['proposed']);
        $this->assertSame(0, BusinessAction::query()->whereBelongsTo($this->location)->count());
    }

    public function test_primary_category_select_preview_and_cancel_leave_state_unchanged(): void
    {
        $this->mockBundleCategories();

        $page = Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'primary_category')
            ->call('selectCategory', 'categories/gcid:dental_clinic', 'Dental clinic');

        $page->assertSet('editing', 'primary_category')
            ->assertSet('categoryChoices', ['categories/gcid:dental_clinic' => 'Dental clinic'])
            ->assertSet('input.categories', [['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic']]);

        $page->call('cancelEdit')
            ->assertSet('editing', null)
            ->assertSet('categoryChoices', [])
            ->assertSet('input', []);

        $this->assertSame(0, BusinessAction::query()->whereBelongsTo($this->location)->count());
    }

    public function test_primary_category_proposal_keeps_the_canonical_identity_and_uses_the_localized_label(): void
    {
        $this->mockBundleCategories();

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'primary_category')
            ->call('selectCategory', 'categories/gcid:dental_clinic', 'Dental clinic')
            ->call('saveProposal')
            ->assertHasNoErrors();

        $action = $this->action('update_primary_category');
        $this->assertSame('awaiting_approval', $action->status);
        $this->assertSame('categories/gcid:dental_clinic', data_get($action->proposed_value, 'name'));
        $this->assertSame('Dental clinic', data_get($action->proposed_value, 'displayName'));
    }

    public function test_additional_categories_prevent_duplicates_and_preserve_unrelated_selection(): void
    {
        $this->mockBundleCategories();
        $this->google['secondary_categories'] = [
            ['name' => 'categories/gcid:cosmetic_dentist', 'displayName' => 'Cosmetic dentist'],
        ];
        $this->snapshot(['secondary_categories' => 'available']);

        $page = Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'additional_categories')
            ->call('selectCategory', 'categories/gcid:dental_clinic', 'Dental clinic')
            ->call('selectCategory', 'categories/gcid:dental_clinic', 'Dental clinic');

        $this->assertSame(
            ['categories/gcid:cosmetic_dentist', 'categories/gcid:dental_clinic'],
            array_keys($page->get('categoryChoices')),
        );
        $page->call('removeCategory', 'categories/gcid:dental_clinic');

        $this->assertSame(['categories/gcid:cosmetic_dentist'], array_keys($page->get('categoryChoices')));
    }

    public function test_category_proposal_rejects_an_unsupported_market_identifier(): void
    {
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('getGoogleBusinessAvailableCategories')->andReturn(['categories' => []]);
        });

        $this->expectException(ValidationException::class);

        app(ProfileProposalService::class)->propose(
            $this->location,
            $this->owner,
            'primary_category',
            ['categories' => [['name' => 'categories/gcid:not_offered_here', 'displayName' => 'Not offered']]],
        );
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

    public function test_description_generation_records_provider_model_prompt_and_cost_in_ai_history(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                'deepseek',
                'deepseek-flash',
                'chat_completions',
                '{}',
                ['description' => 'A factual family dentistry description.'],
                inputTokens: 120,
                outputTokens: 18,
                durationMs: 520,
                estimatedCost: 0.001,
            ));
        });

        Livewire::test(ProfileOptimization::class, ['location' => $this->location->id])
            ->call('edit', 'description')
            ->set('input.text', 'Family dentist, check-ups and cleanings, evening visits.')
            ->call('draftDescription')
            ->assertHasNoErrors();

        $execution = AiExecution::query()->where('operation', 'profile_description_draft')->latest('id')->firstOrFail();
        $this->assertSame('success', $execution->status);
        $this->assertSame('deepseek', $execution->provider);
        $this->assertSame('deepseek-flash', $execution->model);
        $this->assertNotNull(data_get($execution->input_summary, 'prompt_version'));
        $this->assertSame('A factual family dentistry description.', data_get($execution->output_summary, 'description'));
        $this->assertNotNull($execution->estimated_cost);
    }

    public function test_prepared_description_enforces_google_length_and_content_policy(): void
    {
        $service = app(DescriptionPreparationService::class);

        $this->assertContains('The prepared description must be between 1 and 750 characters.', $service->validatePrepared(str_repeat('a', 751)));
        $this->assertContains('The prepared description must not contain website links.', $service->validatePrepared('Visit https://example.com for more.'));
        $this->assertContains('The description contains an unsupported ranking, guarantee or superlative claim.', $service->validatePrepared('We are the best in Austin for family dentistry.'));
        $this->assertSame([], $service->validatePrepared('Family dentistry with a calm, modern practice in Austin.'));
    }

    private function fact(string $key): BusinessFact
    {
        return BusinessFact::query()->whereBelongsTo($this->location)->where('key', $key)->current()->firstOrFail();
    }

    /**
     * @param  array<string, string>  $capabilities
     */
    private function snapshot(array $capabilities = []): ProfileSnapshot
    {
        return ProfileSnapshot::factory()->create([
            'tenant_id' => $this->location->tenant_id,
            'location_id' => $this->location->id,
            'provider' => 'bundle_social',
            'normalized' => $this->google,
            'capability_matrix' => ['description' => 'not_set', 'special_hours' => 'not_set', 'website' => 'available', 'primary_phone' => 'available', 'primary_category' => 'available', 'regular_hours' => 'available', 'available_attributes' => 'available', 'place_actions' => 'available', 'media' => 'available', 'service_list_editable' => 'unsupported', ...$capabilities],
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

    private function mockBundleCategories(): void
    {
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('getGoogleBusinessAvailableCategories')->andReturn([
                'categories' => [
                    ['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic'],
                ],
            ]);
        });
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
