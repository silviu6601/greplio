<?php

namespace App\Mail\Greplio;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReviewRequestTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $messageBody,
        public readonly string $subjectLine = 'Greplio test email',
        private readonly ?string $fromName = null,
        private readonly ?string $fromEmail = null,
        private readonly ?string $replyToEmail = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: filled($this->fromEmail) ? new Address((string) $this->fromEmail, (string) ($this->fromName ?: config('app.name'))) : null,
            replyTo: filled($this->replyToEmail) ? [new Address((string) $this->replyToEmail)] : [],
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.greplio.review-request-test',
        );
    }
}
