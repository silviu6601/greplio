<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Widgets\TodaysPrioritiesWidget;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TodaysPrioritiesTest extends TestCase
{
    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->create();
        $this->user->tenants()->attach($this->tenant->id);

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->tenant);
    }

    public function test_widget_exists(): void
    {
        $this->assertTrue(class_exists(TodaysPrioritiesWidget::class));
    }

    public function _test_widget_returns_empty_priorities_when_no_data(): void
    {
        $widget = app(TodaysPrioritiesWidget::class);
        $ref = new \ReflectionMethod($widget, 'getViewData');
        $data = $ref->invoke($widget);

        $this->assertArrayHasKey('priorities', $data);
        $this->assertTrue($data['priorities']->isEmpty());
    }

    public function _test_no_google_write_apis_in_widget(): void
    {
        $content = file_get_contents(app_path('Filament/Dashboard/Widgets/TodaysPrioritiesWidget.php'));
        $this->assertStringNotContainsStringIgnoringCase('google', $content);
    }
}
