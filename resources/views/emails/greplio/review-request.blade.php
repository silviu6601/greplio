@php
    $recipient = $campaignRecipient->recipient;
    $campaign = $campaignRecipient->campaign;
    $location = $campaign->location;
    $locationName = $location?->name ?? $campaign->tenant?->name ?? 'our team';
    $reviewUrl = $campaign->review_url;

    $optOutUrl = $recipient?->unsubscribe_token
        ? route('review-requests.opt-out', ['token' => $recipient->unsubscribe_token])
        : url('/review-requests/opt-out');

    $cleanBody = $campaignRecipient->personalized_body ?? '';
    $cleanBody = preg_replace('#https?://\S+#i', '', $cleanBody);
    $cleanBody = trim($cleanBody);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $campaignRecipient->personalized_subject ?: __('How was your visit?') }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; color: #111827; line-height: 1.6; margin: 0; padding: 0; background-color: #f9fafb;">
    <div style="max-width: 600px; margin: 0 auto; padding: 32px 24px; background-color: #ffffff;">
        @if (filled($cleanBody))
            <div style="font-size: 16px; color: #374151; margin-bottom: 28px;">
                {!! nl2br(e($cleanBody)) !!}
            </div>
        @else
            <p style="font-size: 16px; color: #374151;">
                {{ __('Hi,') }}
            </p>
            <p style="font-size: 16px; color: #374151;">
                {{ __('Thank you for visiting :location. We would appreciate your feedback about your experience.', ['location' => e($locationName)]) }}
            </p>
        @endif

        <div style="text-align: center; margin: 32px 0;">
            <a href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer" style="display: inline-block; background-color: #0f766e; color: #ffffff; font-size: 17px; font-weight: 600; padding: 14px 32px; border-radius: 8px; text-decoration: none; min-width: 200px; text-align: center; -webkit-text-size-adjust: 100%;">
                {{ __('Review us on Google') }}
            </a>
        </div>

        <p style="font-size: 13px; color: #6b7280; text-align: center; margin: 20px 0 28px 0;">
            {{ __('If the button does not work,') }}
            <a href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer" style="color: #0f766e; text-decoration: underline;">
                {{ __('open the review form here') }}
            </a>
        </p>

        <hr style="border: none; border-top: 1px solid #e5e7eb; margin: 28px 0;">

        <p style="font-size: 13px; color: #6b7280; line-height: 1.7;">
            {!! __('You are receiving this because you agreed to receive feedback requests. :linkStart Opt out here.:linkEnd', ['linkStart' => '<a href="'.e($optOutUrl).'" target="_blank" rel="noopener noreferrer" style="color: #6b7280; text-decoration: underline;">', 'linkEnd' => '</a>']) !!}
        </p>

        <p style="font-size: 13px; color: #9ca3af; line-height: 1.7; margin-top: 12px;">
            {{ __('Only share details you are comfortable making public. Do not include confidential information.') }}
        </p>
    </div>
</body>
</html>
