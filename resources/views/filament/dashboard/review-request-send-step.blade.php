<div class="rounded-lg border border-gray-200 p-4">
    <h3 class="text-sm font-semibold text-gray-950">{{ __('Preview & Send') }}</h3>
    <p class="mt-1 text-sm text-gray-600">
        {{ __('After saving, open the campaign to add contacts, preview messages, and send. Sending is blocked when settings, review links, consent, or compliance checks fail.') }}
    </p>
    <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-gray-600">
        <li>{{ __('Email requires mail provider configuration.') }}</li>
        <li>{{ __('SMS requires Twilio configuration.') }}</li>
        <li>{{ __('Only send to contacts who gave permission.') }}</li>
        <li>{{ __('Never offer rewards or ask only happy customers for reviews.') }}</li>
    </ul>
</div>
