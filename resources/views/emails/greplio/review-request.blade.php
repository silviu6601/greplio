<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $campaignRecipient->personalized_subject ?: __('How was your visit?') }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.5;">
    <div style="max-width: 640px; margin: 0 auto; padding: 24px;">
        <p>{!! nl2br(e($campaignRecipient->personalized_body)) !!}</p>

        <p style="margin: 24px 0;">
            <a href="{{ $campaignRecipient->campaign->review_url }}" style="display: inline-block; background: #111827; color: #ffffff; padding: 10px 16px; border-radius: 6px; text-decoration: none;">
                {{ __('Leave honest feedback') }}
            </a>
        </p>

        <p style="font-size: 12px; color: #6b7280;">
            {{ __('Only share details you are comfortable making public. Do not include confidential information.') }}
        </p>
    </div>
</body>
</html>
