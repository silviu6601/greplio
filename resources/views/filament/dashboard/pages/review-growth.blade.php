<x-filament-panels::page>
    @php
        $data = $this->growthData();
        $summaryCards = $data['summary_cards'] ?? [];
        $setupItems = $data['setup'] ?? [];
        $links = $data['links'] ?? [];
        $qrAssets = $data['qr_assets'] ?? [];
        $requests = $data['requests'] ?? [];
        $templates = $data['templates'] ?? [];
        $recipients = $data['recipients'] ?? [];
        $sendingSettings = $data['sending_settings'] ?? [];
        $performance = $data['performance'] ?? [];
        $sentRequests = (int) ($performance['requests_sent'] ?? 0);
        $newReviews = (int) ($performance['new_reviews'] ?? 0);
        $largestFunnelValue = max(1, $sentRequests, $newReviews);
        $funnelRows = [
            ['label' => __('Requests sent'), 'value' => $sentRequests, 'source' => __('review request send records'), 'tracked' => true],
            ['label' => __('QR/link scans'), 'value' => null, 'source' => __('QR scan tracking'), 'tracked' => false],
            ['label' => __('Clicks'), 'value' => null, 'source' => __('click tracking'), 'tracked' => false],
            ['label' => __('New reviews'), 'value' => $newReviews, 'source' => __('synced reviews'), 'tracked' => true],
        ];
        $tabs = [
            'overview' => __('Overview'),
            'qr-assets' => __('QR Assets'),
            'requests' => __('Requests'),
            'templates' => __('Templates'),
            'recipients' => __('Recipients'),
            'performance' => __('Performance'),
        ];
        $actionCards = [
            ['label' => __('Create QR asset'), 'url' => $links['asset_create']['url'] ?? null, 'enabled' => $links['asset_create']['enabled'] ?? false],
            ['label' => __('Create safe request template'), 'url' => $links['template_create']['url'] ?? null, 'enabled' => $links['template_create']['enabled'] ?? false],
            ['label' => __('Import recipients'), 'url' => $links['recipients']['url'] ?? null, 'enabled' => $links['recipients']['enabled'] ?? false],
            ['label' => __('Configure sending settings'), 'url' => $links['sending_settings']['url'] ?? null, 'enabled' => $links['sending_settings']['enabled'] ?? false],
            ['label' => __('Start review request workflow'), 'url' => $links['campaign_create']['url'] ?? null, 'enabled' => $links['campaign_create']['enabled'] ?? false],
        ];
    @endphp

    <div class="space-y-6" data-greplio-review-growth-workspace>
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-col gap-4 xl:flex-row xl:items-start xl:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review Growth') }}</h2>
                    <p class="mt-1 max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ __('Get more honest Google reviews with QR assets, safe request templates, and compliant request workflows.') }}</p>
                    <p class="mt-2 max-w-3xl text-sm text-gray-500 dark:text-gray-400">{{ __('Requests must ask for honest feedback only. Do not offer incentives or gate requests to happy customers.') }}</p>
                </div>
                <div class="grid gap-2 sm:grid-cols-3">
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="period" aria-label="{{ __('Period') }}">
                            <option value="weekly">{{ __('Weekly') }}</option>
                            <option value="monthly">{{ __('Monthly') }}</option>
                            <option value="custom">{{ __('Custom') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input type="date" wire:model.live="date_from" aria-label="{{ __('From') }}" />
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input type="date" wire:model.live="date_until" aria-label="{{ __('Until') }}" />
                    </x-filament::input.wrapper>
                </div>
            </div>

            <div class="mt-4">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="location_id" aria-label="{{ __('Location') }}">
                        <option value="">{{ __('All accessible locations') }}</option>
                        @foreach ($this->locationOptions() as $locationId => $locationName)
                            <option value="{{ $locationId }}">{{ $locationName }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            <nav class="mt-5 flex gap-2 overflow-x-auto" aria-label="{{ __('Review Growth workspace sections') }}">
                @foreach ($tabs as $anchor => $label)
                    <a href="#{{ $anchor }}" class="shrink-0 rounded-md border border-gray-200 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-gray-800">
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" data-review-growth-summary-cards>
            @foreach ($summaryCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <div class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</div>
                </div>
            @endforeach
        </section>

        <section id="overview" class="grid gap-4 scroll-mt-20 xl:grid-cols-[1.2fr_0.8fr]" data-review-growth-section="overview">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Overview') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Use this checklist to move from review links to safe request workflows.') }}</p>
                <div class="mt-4 grid gap-3 md:grid-cols-2">
                    @foreach ($setupItems as $item)
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-start gap-3">
                                <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full {{ $item['complete'] ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-300' }}">
                                    {{ $item['complete'] ? 'OK' : '-' }}
                                </span>
                                <div>
                                    <div class="text-sm font-medium text-gray-900 dark:text-white">{{ $item['label'] }}</div>
                                    <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $item['detail'] }}</div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Recommended next actions') }}</h3>
                <div class="mt-4 space-y-2">
                    @foreach ($actionCards as $action)
                        @if ($action['enabled'] && $action['url'])
                            <a href="{{ $action['url'] }}" class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                                <span>{{ $action['label'] }}</span>
                                <span aria-hidden="true">-&gt;</span>
                            </a>
                        @else
                            <div class="rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                {{ $action['label'] }} - {{ __('Requires permission') }}
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        </section>

        <section class="grid gap-4 xl:grid-cols-2">
            <article id="qr-assets" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="qr-assets">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('QR Assets') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Download location-specific QR signs and review links.') }}</p>
                    </div>
                    @if (($links['asset_create']['enabled'] ?? false) && ($links['asset_create']['url'] ?? null))
                        <a href="{{ $links['asset_create']['url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Create QR asset') }}</a>
                    @endif
                </div>
                <dl class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Total assets') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $qrAssets['total'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Locations covered') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $qrAssets['locations_covered'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Missing locations') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $qrAssets['missing_locations'] ?? 0 }}</dd></div>
                </dl>
                @if (($links['assets']['enabled'] ?? false) && ($links['assets']['url'] ?? null))
                    <a href="{{ $links['assets']['url'] }}" class="mt-4 inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Download assets') }}</a>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('QR asset tools appear when your role can view review growth assets.') }}</p>
                @endif
            </article>

            <article id="requests" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="requests">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Requests') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Requests must ask for honest feedback only. Do not offer incentives or ask only happy customers.') }}</p>
                    </div>
                    @if (($links['campaign_create']['enabled'] ?? false) && ($links['campaign_create']['url'] ?? null))
                        <a href="{{ $links['campaign_create']['url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Create request campaign') }}</a>
                    @endif
                </div>
                <dl class="mt-4 grid gap-3 sm:grid-cols-4">
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Total') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $requests['total'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Draft') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $requests['draft'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Scheduled') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $requests['scheduled'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Sent') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $requests['sent'] ?? 0 }}</dd></div>
                </dl>
                @if (($links['campaigns']['enabled'] ?? false) && ($links['campaigns']['url'] ?? null))
                    <a href="{{ $links['campaigns']['url'] }}" class="mt-4 inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Manage request campaigns') }}</a>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Review request campaigns appear when your role can view review request workflows.') }}</p>
                @endif
            </article>

            <article id="templates" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="templates">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Templates') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Create safe wording that asks for honest feedback only.') }}</p>
                    </div>
                    @if (($links['template_create']['enabled'] ?? false) && ($links['template_create']['url'] ?? null))
                        <a href="{{ $links['template_create']['url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Create template') }}</a>
                    @endif
                </div>
                <dl class="mt-4 grid gap-3 sm:grid-cols-4">
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Templates') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $templates['total'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Defaults') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $templates['default'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Email') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $templates['email'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('SMS') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $templates['sms'] ?? 0 }}</dd></div>
                </dl>
                @if (($links['templates']['enabled'] ?? false) && ($links['templates']['url'] ?? null))
                    <a href="{{ $links['templates']['url'] }}" class="mt-4 inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Manage templates') }}</a>
                @endif
            </article>

            <article id="recipients" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="recipients">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Recipients') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Manage imported recipients for review request campaigns.') }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Keep consent current and honor opt-outs before sending.') }}</p>
                    </div>
                    @if (($links['recipient_create']['enabled'] ?? false) && ($links['recipient_create']['url'] ?? null))
                        <a href="{{ $links['recipient_create']['url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Add recipient') }}</a>
                    @endif
                </div>
                <dl class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Recipients') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $recipients['total'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Imported') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $recipients['imported'] ?? 0 }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Opted out') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $recipients['opted_out'] ?? 0 }}</dd></div>
                </dl>
                @if (($links['recipients']['enabled'] ?? false) && ($links['recipients']['url'] ?? null))
                    <a href="{{ $links['recipients']['url'] }}" class="mt-4 inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Manage recipients') }}</a>
                @endif
            </article>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="sending-settings">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Sending Settings') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Configure compliant sending defaults, sender details, and opt-out handling.') }}</p>
                </div>
                @if (($links['sending_settings']['enabled'] ?? false) && ($links['sending_settings']['url'] ?? null))
                    <a href="{{ $links['sending_settings']['url'] }}" class="inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Configure sending settings') }}</a>
                @endif
            </div>
            <dl class="mt-4 grid gap-3 sm:grid-cols-4">
                <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Status') }}</dt><dd class="mt-1 text-sm font-semibold">{{ $sendingSettings['status'] ?? __('Not configured') }}</dd></div>
                <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Email sender') }}</dt><dd class="mt-1 text-sm font-semibold">{{ ($sendingSettings['email_ready'] ?? false) ? __('Ready') : __('Not ready') }}</dd></div>
                <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('SMS sender') }}</dt><dd class="mt-1 text-sm font-semibold">{{ ($sendingSettings['sms_ready'] ?? false) ? __('Ready') : __('Not ready') }}</dd></div>
                <div class="rounded-md bg-gray-50 p-3 dark:bg-gray-950"><dt class="text-xs text-gray-500">{{ __('Compliance') }}</dt><dd class="mt-1 text-sm font-semibold">{{ ($sendingSettings['compliance_ready'] ?? false) ? __('Acknowledged') : __('Needed') }}</dd></div>
            </dl>
        </section>

        <section id="performance" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-section="performance">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Performance') }}</h3>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Only real request send records, QR/link tracking, click tracking, and synced reviews are shown here.') }}</p>
            <div class="mt-4 space-y-3">
                @foreach ($funnelRows as $row)
                    <div>
                        <div class="mb-1 flex justify-between gap-3 text-sm">
                            <span class="text-gray-700 dark:text-gray-200">{{ $row['label'] }}</span>
                            <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $row['tracked'] ? number_format($row['value']) : __('Tracking not implemented') }}</span>
                        </div>
                        <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                            @if ($row['tracked'])
                                <div class="h-2 rounded-full bg-teal-600" style="width: {{ $row['value'] > 0 ? max(4, ($row['value'] / $largestFunnelValue) * 100) : 0 }}%"></div>
                            @endif
                        </div>
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $row['source']]) }}</div>
                    </div>
                @endforeach
            </div>
            <div class="mt-4 space-y-2 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                <p>{{ __('QR scan tracking appears after QR assets are used.') }}</p>
                <p>{{ __('Performance appears after QR assets or review requests are used.') }}</p>
                <p>{{ __('Conversion rate appears only after both numerator and denominator are tracked from real request or QR data.') }}</p>
            </div>
        </section>
    </div>
</x-filament-panels::page>
