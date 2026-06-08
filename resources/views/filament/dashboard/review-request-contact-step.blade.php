<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 p-4">
        <h3 class="text-sm font-semibold text-gray-950">{{ __('Add contacts to this campaign') }}</h3>
        <p class="mt-1 text-sm text-gray-600">
            {{ __('Upload a CSV or add contacts manually after saving this campaign. Only upload contacts who gave permission to receive review requests.') }}
        </p>
    </div>

    <div class="grid gap-3 md:grid-cols-3">
        <div class="rounded-lg border border-gray-200 p-4">
            <div class="text-sm font-medium text-gray-950">{{ __('Upload CSV') }}</div>
            <p class="mt-1 text-sm text-gray-600">{{ __('Use CSV upload when you have many contacts.') }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 p-4">
            <div class="text-sm font-medium text-gray-950">{{ __('Add Contact Manually') }}</div>
            <p class="mt-1 text-sm text-gray-600">{{ __('Use manual add for one-off contacts.') }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 p-4">
            <div class="text-sm font-medium text-gray-950">{{ __('Download Sample CSV') }}</div>
            <p class="mt-1 text-sm text-gray-600">{{ __('Download the sample from the Review Requests page or campaign actions.') }}</p>
        </div>
    </div>
</div>
