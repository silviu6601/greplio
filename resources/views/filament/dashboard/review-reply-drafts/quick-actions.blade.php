@php
    /** @var \App\Models\ReviewReplyDraft $record */
    $recordKey = $column->getRecordKey();
    $items = \App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource::leadingQuickActionItems($record);
    $latestDraftText = (string) \App\Models\ReviewReplyDraft::query()
        ->whereKey($record->id)
        ->value('draft_text');
@endphp

@once
    <script>
        window.greplioCopyReviewReplyDraft = async function (draftText) {
            const text = draftText || '';

            const fallbackCopy = () => {
                const textarea = document.createElement('textarea');
                textarea.value = text;
                textarea.setAttribute('readonly', 'readonly');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                textarea.style.pointerEvents = 'none';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                document.execCommand('copy');
                textarea.remove();
            };

            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);

                    return;
                }

                fallbackCopy();
            } catch (error) {
                fallbackCopy();
            }
        };
    </script>
@endonce

<div class="relative z-30 flex justify-center overflow-visible" data-reply-draft-leading-menu>
    <x-filament::dropdown placement="bottom-start" width="xs" teleport>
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
                        x-on:click="{{ ($item['copies_draft'] ?? false) ? 'window.greplioCopyReviewReplyDraft(' . \Illuminate\Support\Js::from($latestDraftText) . ')' : null }}"
                        wire:click="mountTableAction('{{ $item['name'] }}', '{{ $recordKey }}')"
                    >
                        {{ $item['label'] }}
                    </x-filament::dropdown.list.item>
                @endif
            @endforeach
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
