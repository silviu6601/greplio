<?php

namespace App\Mail\Greplio;

use App\Models\ReviewRequestCampaignRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReviewRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ReviewRequestCampaignRecipient $campaignRecipient,
        private readonly ?string $fromName = null,
        private readonly ?string $fromEmail = null,
        private readonly ?string $replyToEmail = null,
    ) {}

    public function envelope(): Envelope
    {
        $from = filled($this->fromEmail)
            ? new Address((string) $this->fromEmail, (string) ($this->fromName ?: config('app.name')))
            : null;

        return new Envelope(
            from: $from,
            replyTo: filled($this->replyToEmail) ? [new Address((string) $this->replyToEmail)] : [],
            subject: $this->campaignRecipient->personalized_subject ?: 'How was your visit?',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.greplio.review-request',
        );
    }
}
