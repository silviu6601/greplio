@php
    /** @var \App\Models\ReviewReplyDraft $record */
    $recordKey = $column->getRecordKey();
    $items = \App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource::leadingQuickActionItems($record);
@endphp

@once
    <script>
        window.greplioCopyReviewReplyDraft = async function (draftText) {
            const showFallback = () => {
                const existing = document.querySelector('[data-greplio-copy-fallback]');

                if (existing) {
                    existing.remove();
                }

                const overlay = document.createElement('div');
                overlay.dataset.greplioCopyFallback = 'true';
                overlay.className = 'fixed inset-0 z-50 flex items-center justify-center bg-gray-950/50 p-4';
                overlay.innerHTML = `
                    <div class="w-full max-w-2xl rounded-xl bg-white p-6 shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
                        <div class="mb-4 flex items-start justify-between gap-4">
                            <div>
                                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Copy Reply Draft') }}</h2>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Select the text and press Ctrl+C / Cmd+C') }}</p>
                            </div>
                            <button type="button" class="fi-icon-btn fi-size-md fi-color-gray" data-greplio-copy-close aria-label="{{ __('Close') }}">
                                <svg class="fi-icon fi-size-md" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <textarea class="fi-input block w-full rounded-lg border-gray-300 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" rows="10" data-greplio-copy-textarea></textarea>
                    </div>
                `;

                const textarea = overlay.querySelector('[data-greplio-copy-textarea]');
                textarea.value = draftText || '';

                overlay.querySelector('[data-greplio-copy-close]').addEventListener('click', () => overlay.remove());
                overlay.addEventListener('click', (event) => {
                    if (event.target === overlay) {
                        overlay.remove();
                    }
                });

                document.body.appendChild(overlay);
                textarea.focus();
                textarea.select();
            };

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(draftText || '');

                    return;
                }

                const textarea = document.createElement('textarea');
                textarea.value = draftText || '';
                textarea.setAttribute('readonly', 'readonly');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                textarea.style.pointerEvents = 'none';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();

                const copied = document.execCommand('copy');
                textarea.remove();

                if (! copied) {
                    showFallback();
                }
            } catch (error) {
                showFallback();
            }
        };
    </script>
@endonce

<div class="flex justify-center" data-reply-draft-leading-menu>
    <x-filament::dropdown placement="bottom-start" width="xs">
        <x-slot name="trigger">
            <x-filament::icon-button
                color="gray"
                icon="heroicon-o-ellipsis-vertical"
                label="{{ __('Reply draft quick actions') }}"
                size="sm"
            />
        </x-slot>

        <x-filament::dropdown.list>
            @foreach ($items as $item)
                @if (array_key_exists('url', $item))
                    <x-filament::dropdown.list.item
                        :color="$item['color'] ?? 'gray'"
                        :href="$item['url']"
                        :icon="$item['icon']"
                        tag="a"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        {{ $item['label'] }}
                    </x-filament::dropdown.list.item>
                @else
                    <x-filament::dropdown.list.item
                        :color="$item['color'] ?? 'gray'"
                        :icon="$item['icon']"
                        x-on:click="{{ ($item['copies_draft'] ?? false) ? 'window.greplioCopyReviewReplyDraft(' . \Illuminate\Support\Js::from((string) $record->draft_text) . ')' : null }}"
                        wire:click="mountTableAction('{{ $item['name'] }}', '{{ $recordKey }}')"
                    >
                        {{ $item['label'] }}
                    </x-filament::dropdown.list.item>
                @endif
            @endforeach
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
