<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Unsubscribed') }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.5;">
    <main style="max-width: 640px; margin: 0 auto; padding: 48px 24px;">
        <h1 style="font-size: 24px; margin-bottom: 12px;">{{ __('You have been unsubscribed from future review requests.') }}</h1>
        <p style="color: #4b5563;">
            {{ __('This opt-out applies to future email review requests. You can close this page.') }}
        </p>
    </main>
</body>
</html>
