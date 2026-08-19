<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Approve Google review reply') }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50">
    <main class="mx-auto max-w-2xl px-4 py-10">
        <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
            <h1 class="text-lg font-semibold text-gray-950">{{ __('Approve Google review reply') }}</h1>
            <dl class="mt-4 grid gap-3 text-sm">
                <div>
                    <dt class="font-medium text-gray-500">{{ __('Location') }}</dt>
                    <dd class="text-gray-950">{{ $approval->location->name }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-gray-500">{{ __('Rating') }}</dt>
                    <dd class="text-gray-950">{{ $approval->review->rating }}/5</dd>
                </div>
                <div>
                    <dt class="font-medium text-gray-500">{{ __('Review') }}</dt>
                    <dd class="text-gray-950">{{ $approval->review->review_text ?: __('Rating only') }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-gray-500">{{ __('Reply') }}</dt>
                    <dd class="whitespace-pre-wrap text-gray-950">{{ $approval->final_reply_text ?? $approval->suggested_reply_text }}</dd>
                </div>
            </dl>
            <div class="mt-6 flex flex-wrap gap-3">
                @if ($magicLinkAllowed)
                <form action="{{ URL::signedRoute('review-reply-approvals.magic.approve', ['approval' => $approval]) }}" method="post">
                    @csrf
                    <button type="submit" class="rounded-md bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">
                        {{ __('Approve and post reply') }}
                    </button>
                </form>
                @else
                    <p class="text-sm font-medium text-amber-700">{{ __('This reply requires platform review and cannot be approved from this link.') }}</p>
                @endif
                <form action="{{ URL::signedRoute('review-reply-approvals.magic.reject', ['approval' => $approval]) }}" method="post">
                    @csrf
                    <button type="submit" class="rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        {{ __('Reject') }}
                    </button>
                </form>
            </div>
        </div>
    </main>
</body>
</html>
