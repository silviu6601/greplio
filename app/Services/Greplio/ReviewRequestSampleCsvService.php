<?php

namespace App\Services\Greplio;

class ReviewRequestSampleCsvService
{
    public function content(): string
    {
        return implode("\n", [
            'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
            'Ana,Example,ana@example.com,+15555550101,yes,yes,both',
            'Mark,Example,mark@example.com,,yes,no,email',
            'Sara,Example,,+15555550102,no,yes,sms',
            '',
        ]);
    }
}
