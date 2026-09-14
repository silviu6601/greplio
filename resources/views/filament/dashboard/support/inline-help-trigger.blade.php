{{-- Shared inline "How it works?" trigger + modal for all page-help pages. --}}
{{-- Rendered by HasPageHelp::getInlineHelpLink() via view()->render().   --}}

<span>
    <button
        type="button"
        x-on:click="$dispatch('open-modal', { id: 'page-help-modal' })"
        class="fi-link fi-color-primary ml-1 inline-flex cursor-pointer items-center gap-1 rounded-sm text-sm font-medium text-custom-600 underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 dark:text-custom-400"
    >
        <x-filament::icon
            icon="heroicon-o-information-circle"
            class="h-4 w-4"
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
