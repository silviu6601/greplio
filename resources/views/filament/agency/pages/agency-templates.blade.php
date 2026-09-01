<x-filament-panels::page>
    <div>
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Template name') }}</label>
                    <input type="text" wire:model="templateName" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Type') }}</label>
                    <select wire:model="templateType" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                        @foreach (\App\Constants\ManagementTemplateType::ALL as $type)
                            <option value="{{ $type }}">{{ str_replace('_', ' ', $type) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="mt-3">
                <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Settings (JSON)') }}</label>
                <textarea wire:model="templateSettingsJson" rows="5" class="mt-1 w-full rounded-lg border-gray-300 font-mono text-xs dark:border-white/10 dark:bg-white/5" placeholder='{"policies":[{"action_type":"google_post_publication","mode":"approval_required","enabled":true}]}'></textarea>
                <p class="mt-1 text-xs text-gray-400">
                    {{ __('Schemas: autonomy = {"policies":[{"action_type","mode","enabled","limits"}]}; review_growth = {"sending":{"email_enabled","from_name",...}}; operations = {"operations_default_owner_user_id"}; reporting = {"report_profile","approval_mode","report_recipients"}; branding = {"report_header","report_footer","contact_email","accent_color","logo_path"}. Provider credentials and location IDs are never accepted.') }}
                </p>
            </div>
            <div class="mt-3">
                {{ $this->createTemplateAction }}
            </div>
        </div>
    </div>

    @php($data = $this->templates())
    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Templates') }}</h2>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($data['templates'] as $template)
                <div class="px-4 py-3">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium text-gray-900 dark:text-white">{{ $template['name'] }}</span>
                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $template['type']) }}</span>
                        <span class="text-xs text-gray-400">v{{ $template['version'] }}</span>
                    </div>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Apply to clients') }}</label>
                            <div class="mt-1 flex max-h-28 flex-wrap gap-2 overflow-y-auto text-xs">
                                @foreach ($data['clients'] as $client)
                                    <label class="flex items-center gap-1 text-gray-600 dark:text-gray-300">
                                        <input type="checkbox" wire:model="applyTargets" value="{{ $client['id'] }}" class="rounded" />
                                        {{ $client['name'] }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        <div class="flex items-start gap-2 pt-5 text-xs text-gray-500 dark:text-gray-400">
                            <input type="checkbox" wire:model="confirmExternalAutonomy" id="confirmExternal" class="mt-0.5 rounded" />
                            <label for="confirmExternal">{{ __('I confirm external autonomy changes (auto-publish / auto-send) after reviewing scope and limits.') }}</label>
                        </div>
                    </div>
                    <div class="mt-2 flex gap-2">
                        {{ $this->previewApplyAction->arguments(['template_id' => $template['id']]) }}
                        {{ $this->applyTemplateAction->arguments(['template_id' => $template['id']]) }}
                    </div>
                </div>
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No templates yet.') }}</div>
            @endforelse
        </div>
    </div>

    @if ($previewRows !== null)
        <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
            <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Application preview') }}</h2>
            </div>
            <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                @foreach ($previewRows as $row)
                    <div class="px-4 py-2.5 text-sm">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="font-medium text-gray-900 dark:text-white">{{ $row['client'] ?? $row['tenant_id'] }}</span>
                            <span class="rounded-full {{ $row['valid'] ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300' : 'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-300' }} px-2 py-0.5 text-xs">
                                {{ $row['valid'] ? ($row['unchanged'] ? __('Unchanged') : __('Changes')) : ($row['reason'] ?? __('Blocked')) }}
                            </span>
                            @if ($row['requires_confirmation'])
                                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">{{ __('External autonomy confirmation required') }}</span>
                            @endif
                        </div>
                        @if (($row['changes'] ?? []) !== [])
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Changes') }}: {{ implode(', ', $row['changes']) }}</p>
                        @endif
                        @if (($row['not_changed'] ?? []) !== [])
                            <p class="mt-0.5 text-xs text-gray-400">{{ __('Not changed') }}: {{ implode(', ', $row['not_changed']) }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</x-filament-panels::page>
