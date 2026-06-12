<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Filament\Dashboard\Resources\Locations\Pages\CreateLocation;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\Locations\Schemas\LocationForm;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use ReflectionClass;

class GreplioLocationResourceTest extends FeatureTest
{
    public function test_locations_page_makes_google_profile_primary_and_manual_secondary(): void
    {
        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString("->label(__('Add location from Google'))", $listSource);
        $this->assertStringContainsString("->label(__('More actions'))", $listSource);
        $this->assertStringContainsString("->label(__('Add manually'))", $listSource);
        $this->assertStringContainsString("->label(__('Check DataForSEO connection'))", $listSource);
        $this->assertStringContainsString('canUseDebugActions', $listSource);
        $this->assertStringContainsString('Add location from Google. Search or connect your Google Business Profile', $tableSource);
        $this->assertStringContainsString('ActionGroup::make', $tableSource);
        $this->assertStringContainsString("Action::make('addManually')", $tableSource);
    }

    public function test_location_forms_and_google_page_have_helpful_cues(): void
    {
        $formSource = file_get_contents((new ReflectionClass(LocationForm::class))->getFileName());
        $googlePage = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/add-location-from-google.blade.php'));

        $this->assertStringContainsString('Manual setup is an advanced fallback.', $formSource);
        $this->assertStringContainsString('Your plan controls how many active monitored locations you can add.', file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName()));
        $this->assertStringContainsString('Example: Greplio Dental Downtown', $formSource);
        $this->assertStringContainsString('Setup Greplio > Connect Google Business Profile', $googlePage);
        $this->assertStringContainsString('Example: Greplio Dental Bucharest', $googlePage);
        $this->assertStringContainsString('Manual setup is only for cases where Google data is not available yet.', $googlePage);
    }

    public function test_location_breadcrumb_sources_include_google_first_path(): void
    {
        $googlePageSource = file_get_contents((new ReflectionClass(AddLocationFromGoogle::class))->getFileName());
        $manualPageSource = file_get_contents((new ReflectionClass(CreateLocation::class))->getFileName());

        $this->assertStringContainsString('Connect Google Business Profile', $googlePageSource);
        $this->assertStringContainsString('Business Profiles', $googlePageSource);
        $this->assertStringContainsString('Connect Google Business Profile', $manualPageSource);
        $this->assertStringContainsString('Add manually', $manualPageSource);
    }
}
