@if ($this->check()['simulated'] ?? false)
    <p class="rounded-lg border border-warning-500 p-3 text-sm font-semibold text-gray-800 dark:text-gray-200" role="note">{{ __('Test record: some competitor details here are simulated, not observed.') }}</p>
@endif
