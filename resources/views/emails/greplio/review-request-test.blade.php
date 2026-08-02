@php
    $cleanBody = $messageBody ?? '';
    $cleanBody = preg_replace('#https?://\S+#i', '', $cleanBody);
    $cleanBody = trim($cleanBody);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subjectLine }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; color: #111827; line-height: 1.6; margin: 0; padding: 0; background-color: #f9fafb;">
    <div style="max-width: 600px; margin: 0 auto; padding: 32px 24px; background-color: #ffffff;">
        @if (filled($cleanBody))
            <div style="font-size: 16px; color: #374151;">
                {!! nl2br(e($cleanBody)) !!}
            </div>
        @else
            <p style="font-size: 16px; color: #374151;">{{ __('This is a test email from Greplio.') }}</p>
        @endif

        <hr style="border: none; border-top: 1px solid #e5e7eb; margin: 28px 0;">

        <p style="font-size: 13px; color: #9ca3af;">
            {{ __('This is a test message sent from Greplio.') }}
        </p>
    </div>
</body>
</html>
