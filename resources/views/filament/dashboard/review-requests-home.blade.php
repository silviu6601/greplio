{{--
    Step 32A - one compact contextual setup banner.

    The permanent four-step onboarding panel and the four status dashboards were
    removed from the normal ready state. This banner renders only while sending
    cannot work yet (no usable sender, or compliance not acknowledged); the page
    hides it completely once the minimum viable sender + compliance state is ready.
--}}
@php($banner = $banner ?? null)

@if (is_array($banner))
    <section class="rounded-xl border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-400/20 dark:bg-amber-400/10">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm font-medium text-amber-900 dark:text-amber-200">{{ $banner['message'] }}</p>
            <x-filament::button tag="a" href="{{ $banner['url'] }}" size="sm" color="warning">
                {{ $banner['action_label'] }}
            </x-filament::button>
        </div>
    </section>
@endif
