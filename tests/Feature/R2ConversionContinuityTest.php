<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\RegisterController;
use Illuminate\Auth\AuthenticationException;

class R2ConversionContinuityTest extends FeatureTest
{
    public function test_public_conversion_page_requires_authentication(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->get(route('prospect-connect.show'));
    }

    public function test_public_conversion_page_shows_the_audited_business(): void
    {
        $user = $this->createUser();

        $this->actingAs($user)
            ->withSession([
                'prospect_conversion' => [
                    'report_uuid' => 'report-uuid',
                    'business_name' => 'Radiant Plumbing',
                    'address' => 'Austin, TX',
                ],
            ])
            ->get(route('prospect-connect.show'))
            ->assertSuccessful()
            ->assertSee('Radiant Plumbing')
            ->assertSee('Connect Google Business Profile');
    }

    public function test_registration_redirects_a_public_conversion_to_the_connect_step(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        session()->put('prospect_conversion', [
            'report_uuid' => 'report-uuid',
            'business_name' => 'Radiant Plumbing',
            'address' => 'Austin, TX',
        ]);

        $path = app(RegisterController::class)->redirectPath();

        $this->assertSame(route('prospect-connect.show'), $path);
    }
}
