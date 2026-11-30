<?php

namespace Tests\Feature;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

class PasswordRecoveryTest extends FeatureTest
{
    public function test_password_reset_request_page_renders(): void
    {
        $this->get(route('password.request'))->assertSuccessful();
    }

    public function test_password_reset_link_is_sent_for_a_known_user(): void
    {
        Notification::fake();
        $user = $this->createUser();

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_a_user_can_reset_their_password_with_a_valid_token(): void
    {
        $user = $this->createUser();
        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'New-Strong-Password-123!',
            'password_confirmation' => 'New-Strong-Password-123!',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('New-Strong-Password-123!', (string) $user->refresh()->password));
    }
}
