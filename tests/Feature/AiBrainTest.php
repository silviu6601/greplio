<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiBrain;
use App\Models\AiBrainFeature;
use Database\Seeders\AiBrainSeeder;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AiBrainTest extends FeatureTest
{
    public function test_admin_can_see_the_feature_registry_and_prompt_state(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->actingAs($this->createAdminUser());

        $this->get(AiBrain::getUrl([], true, 'admin'))
            ->assertSuccessful()
            ->assertSee(__('Feature registry'))
            ->assertSee('Review replies')
            ->assertSee(__('No application-owned AI prompts exist yet.'));

        $this->assertSame(14, AiBrainFeature::query()->count());
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'communication_engagement']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'ui_ux_accessibility']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'onboarding', 'status' => 'active']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'ui_ux_accessibility', 'status' => 'active']);
        $this->assertSame(1, AiBrainFeature::query()->where('status', 'deferred')->count());
    }

    public function test_non_admin_users_cannot_reach_the_ai_brain(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);

        $this->assertFalse(AiBrain::canAccess());

        try {
            $this->get(AiBrain::getUrl([], true, 'admin'))->assertForbidden();
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_ai_brain_seeder_is_idempotent(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->seed(AiBrainSeeder::class);

        $this->assertSame(14, AiBrainFeature::query()->count());
    }
}
