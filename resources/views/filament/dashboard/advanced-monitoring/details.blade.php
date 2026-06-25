<div class="space-y-5">
    @foreach ($sections as $section)
        <section class="space-y-3">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $section['heading'] }}</h3>

            @if (! empty($section['rows']))
                <dl class="grid gap-3 sm:grid-cols-2">
                    @foreach ($section['rows'] as $label => $value)
                        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-800 dark:bg-gray-900">
                            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                            <dd class="mt-1 break-words text-sm text-gray-950 dark:text-white">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif

            @if (! empty($section['empty']))
                <p class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
                    {{ $section['empty'] }}
                </p>
            @endif

            @if (! empty($section['json']))
                <pre class="max-h-96 overflow-auto rounded-lg border border-gray-200 bg-gray-950 p-4 text-xs leading-5 text-gray-100 dark:border-gray-800"><code>{{ $section['json'] }}</code></pre>
            @endif
        </section>
    @endforeach
</div>
