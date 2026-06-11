<?php

namespace App\Console\Commands;

use App\Mail\TestEmail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

#[Signature('greplio:mail-diagnostics {--send-test-to= : Optional recipient for a safe test email} {--sync : Send immediately without queueing} {--json : Emit machine-readable JSON}')]
#[Description('Inspect mail configuration and optionally send a safe diagnostic email without exposing secrets.')]
class GreplioMailDiagnosticsCommand extends Command
{
    /**
     * @var array<string, mixed>
     */
    private array $result = [];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->result = [
            'mailer' => config('mail.default'),
            'transport' => $this->mailerConfig('transport'),
            'host' => $this->mailerConfig('host'),
            'port' => $this->mailerConfig('port'),
            'from_address' => config('mail.from.address'),
            'from_domain' => $this->domainFromEmail(config('mail.from.address')),
            'username_configured' => filled($this->mailerConfig('username')),
            'username_domain' => $this->domainFromEmail($this->mailerConfig('username')),
            'password_configured' => filled($this->mailerConfig('password')),
            'readiness' => $this->readinessChecks(),
            'status' => 'not_sent',
            'message' => 'Mail configuration inspected. No test email requested.',
        ];

        $recipient = $this->option('send-test-to');

        if (filled($recipient)) {
            if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                $this->result['status'] = 'failed';
                $this->result['message'] = 'The --send-test-to value must be a valid email address.';

                return $this->render(self::FAILURE);
            }

            $this->sendTestEmail((string) $recipient);
        }

        return $this->render($this->result['status'] === 'failed' ? self::FAILURE : self::SUCCESS);
    }

    private function sendTestEmail(string $recipient): void
    {
        $mail = new TestEmail(
            'Greplio mail diagnostics',
            '<p>This is a safe Greplio mail diagnostics message.</p>'
        );

        try {
            if ((bool) $this->option('sync')) {
                Mail::to($recipient)->send($mail);

                $this->result['status'] = 'sent_to_mailer';
                $this->result['message'] = 'Test email was handed to the configured mailer.';

                return;
            }

            Mail::to($recipient)->queue($mail);

            $this->result['status'] = 'queued';
            $this->result['message'] = 'Test email queued. Horizon/queue worker must process it before SMTP delivery.';
        } catch (Throwable $exception) {
            $this->result['status'] = 'failed';
            $this->result['message'] = 'Mail diagnostic failed: '.$exception::class.': '.$this->sanitize($exception->getMessage());
        }
    }

    private function mailerConfig(string $key): mixed
    {
        $mailer = config('mail.default');

        return config("mail.mailers.{$mailer}.{$key}");
    }

    /**
     * @return array<int, array{status:string, check:string, message:string}>
     */
    private function readinessChecks(): array
    {
        $checks = [];
        $fromAddress = config('mail.from.address');
        $fromDomain = $this->domainFromEmail($fromAddress);
        $usernameDomain = $this->domainFromEmail($this->mailerConfig('username'));
        $port = (int) $this->mailerConfig('port');
        $encryption = $this->mailerConfig('encryption');

        $checks[] = filled($fromAddress) && $fromDomain !== 'example.com'
            ? $this->check('pass', 'from_address', 'From address is configured and is not example.com.')
            : $this->check('warn', 'from_address', 'From address must not be hello@example.com or any example.com address in staging.');

        if (filled($fromDomain) && filled($usernameDomain) && $fromDomain !== $usernameDomain) {
            $checks[] = $this->check('warn', 'sender_alignment', 'From address domain differs from SMTP username domain; verify the provider allows this sender.');
        } else {
            $checks[] = $this->check('pass', 'sender_alignment', 'From address and SMTP sender domain appear aligned or no username domain is available.');
        }

        if ($port === 465 && $encryption !== 'ssl') {
            $checks[] = $this->check('warn', 'port_encryption', 'SMTP port 465 usually requires SSL encryption.');
        } elseif ($port === 587 && $encryption !== 'tls') {
            $checks[] = $this->check('warn', 'port_encryption', 'SMTP port 587 usually requires STARTTLS/TLS encryption.');
        } else {
            $checks[] = $this->check('pass', 'port_encryption', 'SMTP port/encryption pairing has no common warning.');
        }

        return $checks;
    }

    /**
     * @return array{status:string, check:string, message:string}
     */
    private function check(string $status, string $check, string $message): array
    {
        return compact('status', 'check', 'message');
    }

    private function domainFromEmail(mixed $value): ?string
    {
        if (! is_string($value) || ! str_contains($value, '@')) {
            return null;
        }

        return strtolower((string) str($value)->afterLast('@'));
    }

    private function sanitize(string $message): string
    {
        foreach ($this->secretValues() as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        $message = preg_replace('/([?&](?:password|secret|token|key|api_key)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        $message = preg_replace('/\b(?:password|secret|token|api[_-]?key)\s*[:=]\s*[^\s]+/i', '[redacted]', $message) ?? $message;
        $message = preg_replace('#://([^:/\s]+):([^@\s]+)@#', '://[redacted]@', $message) ?? $message;

        return $message;
    }

    /**
     * @return array<int, string>
     */
    private function secretValues(): array
    {
        return collect([
            $this->mailerConfig('username'),
            $this->mailerConfig('password'),
            config('services.mailgun.secret'),
            config('services.postmark.token'),
            config('services.ses.key'),
            config('services.ses.secret'),
            config('services.twilio.token'),
            config('services.stripe.secret'),
            config('services.lemon_squeezy.api_key'),
            config('services.dataforseo.password'),
        ])
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->all();
    }

    private function render(int $exitCode): int
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode($this->result, JSON_PRETTY_PRINT));

            return $exitCode;
        }

        $this->table(['Setting', 'Value'], [
            ['Default mailer', (string) $this->result['mailer']],
            ['Transport', (string) ($this->result['transport'] ?? 'not configured')],
            ['SMTP host', (string) ($this->result['host'] ?? 'not configured')],
            ['SMTP port', (string) ($this->result['port'] ?? 'not configured')],
            ['From address', (string) ($this->result['from_address'] ?? 'not configured')],
            ['Username configured', $this->result['username_configured'] ? 'yes' : 'no'],
            ['Username domain', (string) ($this->result['username_domain'] ?? 'not available')],
            ['Password configured', $this->result['password_configured'] ? 'yes' : 'no'],
            ['Status', (string) $this->result['status']],
            ['Message', (string) $this->result['message']],
        ]);

        foreach ($this->result['readiness'] as $check) {
            $check['status'] === 'warn'
                ? $this->warn($check['message'])
                : $this->info($check['message']);
        }

        if ($this->result['status'] === 'queued') {
            $this->warn('If Horizon marks the job DONE but the email is missing, check SMTP provider logs, spam, DNS, SPF/DKIM/DMARC, and sender-domain alignment.');
        }

        return $exitCode;
    }
}
