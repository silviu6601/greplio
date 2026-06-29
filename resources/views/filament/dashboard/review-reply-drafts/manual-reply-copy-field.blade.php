<div class="space-y-2" data-manual-reply-copy-field>
    <div class="flex items-center justify-between gap-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Use this field to copy the reply exactly as it will be pasted. New lines are preserved.') }}
        </p>
        <button
            type="button"
            class="fi-btn fi-color-gray fi-size-sm fi-btn-size-sm"
            data-manual-reply-copy-button
            data-copy-textarea-id="{{ $copyTextareaId }}"
            data-editable-textarea-id="{{ $editableTextareaId }}"
            data-default-text="{{ __('Copy') }}"
            data-copied-text="{{ __('Suggested reply copied') }}"
            data-manual-text="{{ __('Text selected. Press Ctrl+C / Cmd+C to copy.') }}"
            onclick="
                (async (button) => {
                    const copyField = document.getElementById(button.dataset.copyTextareaId);
                    const editableField = document.getElementById(button.dataset.editableTextareaId);
                    const label = button.querySelector('[data-copy-label]');
                    const defaultText = button.dataset.defaultText || 'Copy';
                    const setLabel = (message) => {
                        if (label) {
                            label.textContent = message;
                        }
                    };
                    const restoreLabel = () => {
                        window.setTimeout(() => setLabel(defaultText), 2200);
                    };
                    const selectCopyField = () => {
                        copyField.focus();
                        copyField.select();
                    };

                    if (! copyField) {
                        return;
                    }

                    if (editableField && typeof editableField.value === 'string') {
                        copyField.value = editableField.value;
                    }

                    try {
                        if (navigator.clipboard && window.isSecureContext) {
                            await navigator.clipboard.writeText(copyField.value || '');
                            setLabel(button.dataset.copiedText || 'Suggested reply copied');
                            restoreLabel();

                            return;
                        }

                        selectCopyField();

                        if (document.execCommand('copy')) {
                            setLabel(button.dataset.copiedText || 'Suggested reply copied');
                            restoreLabel();

                            return;
                        }
                    } catch (error) {
                        selectCopyField();
                    }

                    setLabel(button.dataset.manualText || 'Text selected. Press Ctrl+C / Cmd+C to copy.');
                })(this)
            "
        >
            <x-filament::icon
                icon="heroicon-o-clipboard-document"
                class="fi-btn-icon"
            />
            <span data-copy-label>{{ __('Copy') }}</span>
        </button>
    </div>

    <textarea
        id="{{ $copyTextareaId }}"
        class="block min-h-28 w-full rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm text-gray-950 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
        readonly
        data-greplio-reply-draft-copy-textarea
    >{{ $draftText }}</textarea>
</div>
