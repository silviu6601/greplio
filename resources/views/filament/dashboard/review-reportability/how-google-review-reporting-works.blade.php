<section class="mt-6 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-white/10 dark:bg-white/5">
    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">
        {{ __('How Google review reporting works') }}
    </h2>

    <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
        @foreach ($steps as $step)
            <li>{{ $step }}</li>
        @endforeach
    </ol>

    <p class="mt-3 text-sm font-medium text-gray-700 dark:text-gray-200">
        {{ $truth }}
    </p>
</section>
