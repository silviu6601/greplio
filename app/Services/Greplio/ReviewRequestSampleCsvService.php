<?php

namespace App\Services\Greplio;

class ReviewRequestSampleCsvService
{
    public function content(): string
    {
        return implode("\n", [
            'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
            'Ana,Example,ana@example.com,+15555550101,yes,yes,both,csv,2026-06-01 10:00:00,Asked at checkout',
            'Mark,Example,mark@example.com,,yes,no,email,csv,2026-06-01 10:00:00,Asked after visit',
            'Sara,Example,,+15555550102,no,yes,sms,csv,2026-06-01 10:00:00,Asked at front desk',
            '',
        ]);
    }
}
