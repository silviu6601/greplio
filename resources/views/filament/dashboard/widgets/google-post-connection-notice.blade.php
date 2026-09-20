@php
    $notice = $this->notice();
@endphp

<div>
    @if ($notice !== null)
        <div
            data-google-post-connection-notice
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-950"
        >
            <p class="text-sm text-amber-900 dark:text-amber-200">
                {{ trans_choice(
                    '{1} :count location needs a Google connection before posts can be published.|[2,*] :count locations need a Google connection before posts can be published.',
                    $notice['count'],
                    ['count' => $notice['count']],
                ) }}
            </p>
            <x-filament::link :href="$notice['url']" size="sm" icon="heroicon-m-arrow-top-right-on-square">
                {{ __('Connect Google') }}
            </x-filament::link>
        </div>
    @endif
</div>
