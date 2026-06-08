<?php

namespace App\Mail\Greplio;

use App\Models\WeeklyReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HqReportMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public WeeklyReport $report,
        private readonly string $pdfBytes,
        private readonly string $filename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('Greplio HQ Report: :start to :end', [
                'start' => $this->report->period_start?->toDateString(),
                'end' => $this->report->period_end?->toDateString(),
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.greplio.hq-report',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdfBytes, $this->filename)
                ->withMime('application/pdf'),
        ];
    }
}
