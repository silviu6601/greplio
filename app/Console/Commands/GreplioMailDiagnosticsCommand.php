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
            'username_configured' => filled($this->mailerConfig('username')),
            'password_configured' => filled($this->mailerConfig('password')),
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
            ['Password configured', $this->result['password_configured'] ? 'yes' : 'no'],
            ['Status', (string) $this->result['status']],
            ['Message', (string) $this->result['message']],
        ]);

        if ($this->result['status'] === 'queued') {
            $this->warn('If Horizon marks the job DONE but the email is missing, check SMTP provider logs, spam, DNS, and SPF/DKIM/DMARC alignment.');
        }

        return $exitCode;
    }
}
