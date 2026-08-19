<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Review reply approval result') }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50">
    <main class="mx-auto max-w-xl px-4 py-10">
        <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
            <h1 class="text-lg font-semibold text-gray-950">{{ __('Review reply approval result') }}</h1>
            <p class="mt-3 text-sm text-gray-700">
                @if ($status === 'approved')
                    {{ __('The reply was approved and posted through Bundle.social.') }}
                @elseif ($status === 'blocked')
                    {{ __('This reply requires platform review and was not posted from this link.') }}
                @else
                    {{ __('The reply was rejected and was not posted.') }}
                @endif
            </p>
        </div>
    </main>
</body>
</html>
