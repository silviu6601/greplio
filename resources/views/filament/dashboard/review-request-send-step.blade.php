<div class="rounded-lg border border-gray-200 p-4">
    <h3 class="text-sm font-semibold text-gray-950">{{ __('Preview & Send') }}</h3>
    <p class="mt-1 text-sm text-gray-600">
        {{ __('Save this campaign first, then select leads and send or schedule it. Sending is blocked when settings, review links, consent, or compliance checks fail.') }}
    </p>
    <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li>{{ __('Email requires your SMTP sender settings.') }}</li>
        <li>{{ __('SMS requires your Twilio sender settings.') }}</li>
        <li>{{ __('Only send to selected leads who gave permission.') }}</li>
        <li>{{ __('Never offer rewards or ask only happy customers for reviews.') }}</li>
    </ul>
</div>
