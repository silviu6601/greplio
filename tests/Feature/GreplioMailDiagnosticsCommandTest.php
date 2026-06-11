<?php

namespace Tests\Feature;

use App\Mail\TestEmail;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class GreplioMailDiagnosticsCommandTest extends FeatureTest
{
    public function test_command_is_registered_with_description(): void
    {
        $this->artisan('list greplio')
            ->expectsOutputToContain('greplio:mail-diagnostics')
            ->assertSuccessful();

        $source = file_get_contents(app_path('Console/Commands/GreplioMailDiagnosticsCommand.php'));

        $this->assertStringContainsString('Inspect mail configuration and optionally send a safe diagnostic email without exposing secrets.', $source);
    }

    public function test_command_runs_without_sending(): void
    {
        Mail::fake();

        $this->artisan('greplio:mail-diagnostics')
            ->expectsOutputToContain('not_sent')
            ->assertExitCode(0);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_output_does_not_reveal_configured_secrets(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp.username', 'smtp-user-secret');
        config()->set('mail.mailers.smtp.password', 'smtp-password-secret');
        config()->set('services.mailgun.secret', 'mailgun-api-secret');

        $this->artisan('greplio:mail-diagnostics')
            ->doesntExpectOutputToContain('smtp-user-secret')
            ->doesntExpectOutputToContain('smtp-password-secret')
            ->doesntExpectOutputToContain('mailgun-api-secret')
            ->assertExitCode(0);
    }

    public function test_send_test_to_queues_safe_test_email(): void
    {
        Mail::fake();

        $this->artisan('greplio:mail-diagnostics --send-test-to=ops@example.test')
            ->expectsOutputToContain('queued')
            ->assertExitCode(0);

        Mail::assertQueued(TestEmail::class, fn (TestEmail $mail): bool => $mail->hasTo('ops@example.test'));
    }

    public function test_sync_failure_is_sanitized(): void
    {
        config()->set('mail.mailers.smtp.username', 'smtp-user-secret');
        config()->set('mail.mailers.smtp.password', 'smtp-password-secret');

        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new RuntimeException('SMTP rejected password=smtp-password-secret api_key=abc123 smtp://smtp-user-secret:secret-pass@example.test'));

        $exitCode = Artisan::call('greplio:mail-diagnostics', [
            '--send-test-to' => 'ops@example.test',
            '--sync' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('failed', $output);
        $this->assertStringContainsString(RuntimeException::class, $output);
        $this->assertStringNotContainsString('smtp-password-secret', $output);
        $this->assertStringNotContainsString('abc123', $output);
        $this->assertStringNotContainsString('smtp-user-secret:secret-pass', $output);
    }
}
