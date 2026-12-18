<div class="mt-3 space-y-4">
    @if ($error)
        <p class="rounded-lg bg-red-50 px-4 py-3 text-sm font-semibold text-red-800" role="alert">{{ $error }}</p>
    @endif

    @forelse ($questions as $opportunity)
        @php($key = $opportunity['offering_key'] ?? \Illuminate\Support\Str::slug($opportunity['offering'] ?? ''))
        <article class="rounded-xl border border-slate-200 bg-white p-5" wire:key="question-{{ $key }}">
            <h4 class="text-base font-semibold text-slate-950">{{ $opportunity['title'] }}</h4>
            <p class="mt-1 text-sm leading-6 text-slate-700">{{ $opportunity['summary'] }}</p>
            <p class="mt-2 text-sm leading-6 text-slate-700">{{ $opportunity['why_it_matters'] }}</p>

            @if ($savedId === $key)
                <p class="mt-3 rounded-lg bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800">Thank you. Your answer is saved and Greplio will not ask again.</p>
            @else
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" wire:click="answer('{{ $key }}', 'yes_business_hours', 'business_hours')" wire:loading.attr="disabled" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60">Yes, during business hours</button>
                    <button type="button" wire:click="answer('{{ $key }}', 'yes_247', '24/7')" wire:loading.attr="disabled" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-primary-300 px-4 py-2 text-sm font-semibold text-primary-700 hover:bg-primary-50 disabled:cursor-not-allowed disabled:opacity-60">Yes, 24/7</button>
                    <button type="button" wire:click="answer('{{ $key }}', 'no')" wire:loading.attr="disabled" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60">No</button>
                    <button type="button" wire:click="answer('{{ $key }}', 'unsure')" wire:loading.attr="disabled" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60">I'm not sure</button>
                    <button type="button" wire:click="answer('{{ $key }}', 'ask_later')" wire:loading.attr="disabled" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60">Ask me later</button>
                </div>
            @endif
        </article>
    @empty
        <p class="text-sm text-slate-700">No confirmation questions right now.</p>
    @endforelse
</div>
