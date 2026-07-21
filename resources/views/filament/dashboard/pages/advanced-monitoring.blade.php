<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-3">
        {{-- Review Import History --}}
        <a
            href="{{ $this->reviewImportHistoryUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review Import History') }}</h2>
                @php $rh = $this->reviewHealth(); @endphp
                <span @class([
                    'text-xs font-medium px-2 py-0.5 rounded-full',
                    'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $rh['status'] === 'healthy',
                    'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $rh['status'] === 'stale',
                    'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $rh['status'] === 'no_data',
                ])>
                    {{ $rh['status'] === 'healthy' ? __('Healthy') : ($rh['status'] === 'stale' ? __('Stale') : __('No Data')) }}
                </span>
            </div>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('See whether review imports completed and whether new reviews were found.') }}
            </p>
            @if ($rh['latest_at'])
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Last import: :time. :count in last 24h.', ['time' => \Illuminate\Support\Carbon::parse($rh['latest_at'])->diffForHumans(), 'count' => $rh['imported_24h']]) }}
                </p>
            @endif
            @if ($rh['action'])
                <p class="mt-1 text-xs {{ $rh['stale'] ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400' }}">
                    {{ $rh['action'] }}
                </p>
            @endif
        </a>

        {{-- Google Profile Data Updates --}}
        <a
            href="{{ $this->googleProfileDataUpdatesUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Profile Data Updates') }}</h2>
                @php $ph = $this->profileHealth(); @endphp
                <span @class([
                    'text-xs font-medium px-2 py-0.5 rounded-full',
                    'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $ph['status'] === 'healthy',
                    'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $ph['status'] === 'stale',
                    'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $ph['status'] === 'no_data',
                ])>
                    {{ $ph['status'] === 'healthy' ? __('Healthy') : ($ph['status'] === 'stale' ? __('Stale') : __('No Data')) }}
                </span>
            </div>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('See recent Google profile data imports and public profile changes.') }}
            </p>
            @if ($ph['latest_at'])
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Last snapshot: :time. :count in last 24h.', ['time' => \Illuminate\Support\Carbon::parse($ph['latest_at'])->diffForHumans(), 'count' => $ph['imported_24h']]) }}
                </p>
            @endif
            @if ($ph['action'])
                <p class="mt-1 text-xs {{ $ph['stale'] ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400' }}">
                    {{ $ph['action'] }}
                </p>
            @endif
        </a>

        {{-- Google Live Checks --}}
        <a
            href="{{ $this->googleLiveChecksUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Live Checks') }}</h2>
                @php $lh = $this->liveCheckHealth(); @endphp
                <span @class([
                    'text-xs font-medium px-2 py-0.5 rounded-full',
                    'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $lh['status'] === 'healthy',
                    'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $lh['status'] === 'stale',
                    'bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200' => $lh['status'] === 'failing',
                    'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $lh['status'] === 'no_data',
                ])>
                    {{ $lh['status'] === 'healthy' ? __('Healthy') : ($lh['status'] === 'stale' ? __('Stale') : ($lh['status'] === 'failing' ? __('Failing') : __('No Data'))) }}
                </span>
            </div>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('View recent live Google data checks and troubleshooting history.') }}
            </p>
            @if ($lh['latest_at'])
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Last check: :time.', ['time' => \Illuminate\Support\Carbon::parse($lh['latest_at'])->diffForHumans()]) }}
                </p>
            @endif
            @if ($lh['action'])
                <p class="mt-1 text-xs {{ $lh['status'] === 'failing' || $lh['status'] === 'stale' ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400' }}">
                    {{ $lh['action'] }}
                </p>
            @endif
        </a>

        {{-- Google Review Policy Cache --}}
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Review Policy Cache') }}</h2>
                @php $pch = $this->policyCacheHealth(); @endphp
                <span @class([
                    'text-xs font-medium px-2 py-0.5 rounded-full',
                    'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200' => $pch['badge'] === 'healthy',
                    'bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200' => $pch['badge'] === 'warning',
                    'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200' => $pch['badge'] === 'fallback',
                    'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200' => $pch['badge'] === 'failing',
                ])>
                    {{ $pch['label'] }}
                </span>
            </div>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('Status: :status. Last checked: :checked.', [
                    'status' => $this->googlePolicySnapshot()['policy_source_status'],
                    'checked' => $this->googlePolicySnapshot()['policy_last_checked_at'] ?? __('fallback pack'),
                ]) }}
            </p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ trans_choice(':count category-pack change logged|:count category-pack changes logged', count($this->googlePolicyChangeLog()), ['count' => count($this->googlePolicyChangeLog())]) }}
            </p>
            @if ($pch['action'])
                <p class="mt-1 text-xs {{ $pch['badge'] === 'healthy' ? 'text-gray-500 dark:text-gray-400' : 'text-yellow-600 dark:text-yellow-400' }}">
                    {{ $pch['action'] }}
                </p>
            @endif
        </section>
    </div>
</x-filament-panels::page>
