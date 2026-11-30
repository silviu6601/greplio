{{-- Shared inline "How it works?" trigger + modal for all page-help pages. --}}
{{-- Rendered by HasPageHelp::getInlineHelpLink() via view()->render().   --}}

<span>
    <button
        type="button"
        x-on:click="$dispatch('open-modal', { id: 'page-help-modal' })"
        class="fi-link inline-flex min-h-11 items-center gap-1 text-sm font-medium text-primary-700 hover:text-primary-800 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-700 focus-visible:ring-offset-2 dark:text-primary-300 dark:hover:text-primary-200 dark:focus-visible:ring-primary-300 dark:focus-visible:ring-offset-gray-900"
    >
        <x-filament::icon
            icon="heroicon-o-information-circle"
            class="h-4 w-4"
            aria-hidden="true"
        />
        {{ __('How it works?') }}
    </button>

    <x-filament::modal
        id="page-help-modal"
        width="lg"
        :heading="__('How it works?')"
    >
        <div class="prose prose-sm max-w-none text-gray-700 dark:text-gray-300">
            {!! $content !!}
        </div>

        <x-slot name="footer">
            <x-filament::button
                color="gray"
                x-on:click="$dispatch('close-modal', { id: 'page-help-modal' })"
            >
                {{ __('Close') }}
            </x-filament::button>
        </x-slot>
    </x-filament::modal>
</span>
