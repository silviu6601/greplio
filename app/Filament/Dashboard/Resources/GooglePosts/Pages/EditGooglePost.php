<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

class EditGooglePost extends EditRecord
{
    protected static string $resource = GooglePostResource::class;

    public function getHeading(): string
    {
        return __('Review & edit Google post');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Review the text and image before publishing to Google.');
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('Save changes'));
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getScheduleAction(),
            $this->getPublishAction(),
            $this->getCancelFormAction(),
        ];
    }

    protected function getScheduleAction(): Action
    {
        return Action::make('schedule')
            ->label(__('Schedule'))
            ->icon('heroicon-o-calendar-days')
            ->color('gray')
            ->visible(fn (): bool => $this->canActOnPost())
            ->schema([
                DateTimePicker::make('scheduled_for')
                    ->label(__('Schedule for'))
                    ->seconds(false)
                    ->helperText(fn (): string => __('Times are in :timezone, the location local time.', ['timezone' => $this->formTimezone()]))
                    ->required(),
            ])
            ->action('schedule');
    }

    public function schedule(array $data = []): void
    {
        $timezone = $this->formTimezone();
        $raw = $data['scheduled_for'] ?? null;
        if (blank($raw)) {
            Notification::make()
                ->title(__('Could not schedule post.'))
                ->body(__('Choose a future date and time in :timezone.', ['timezone' => $timezone]))
                ->danger()
                ->send();

            return;
        }
        $scheduled = Carbon::parse((string) $raw, $timezone);

        if (! $scheduled->isFuture()) {
            Notification::make()
                ->title(__('Could not schedule post.'))
                ->body(__('Choose a future date and time in :timezone.', ['timezone' => $timezone]))
                ->danger()
                ->send();

            return;
        }

        $this->data['publish_mode'] = 'schedule';
        $this->data['scheduled_for'] = (string) $data['scheduled_for'];
        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        $this->publishRecord('schedule', __('Post scheduled for Google.'));
        $this->redirect(GooglePostResource::getUrl('index'));
    }

    protected function getPublishAction(): Action
    {
        return Action::make('publishToGoogle')
            ->label(__('Publish to Google'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success')
            ->visible(fn (): bool => $this->canActOnPost())
            ->requiresConfirmation()
            ->modalHeading(__('Publish to Google?'))
            ->modalContent(fn (): HtmlString => new HtmlString(GooglePostResource::publishConfirmationHtml($this->data, $this->record)))
            ->modalSubmitActionLabel(__('Publish to Google'))
            ->action(function (): void {
                $this->publishToGoogle();
            });
    }

    public function publishToGoogle(): void
    {
        $this->data['publish_mode'] = 'publish_now';
        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        $this->publishRecord('now', __('Post submitted to Google publishing.'));
        $this->redirect(GooglePostResource::getUrl('index'));
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['post_type'] = $data['post_type'] ?? 'update';

        if (blank($data['language_code'] ?? null)) {
            $data['language_code'] = GooglePostResource::defaultLanguageCode((int) ($data['location_id'] ?? $this->record->location_id ?? 0));
        }

        return $data;
    }

    /**
     * Livewire poll target used while an async image generation is active.
     * Hydrates the form state once the background job attached the image.
     */
    public function refreshGooglePostImageGeneration(): void
    {
        $fresh = LocationSeoSuggestion::query()->find((int) $this->record->id);
        if (
            $fresh === null
            || blank($fresh->generated_image_path)
            /*
             * Step 29C — a regeneration replaces the image, so hydrate whenever
             * the record's image is newer than what the form is showing.
             */
            || ($this->data['generated_image_path'] ?? null) === $fresh->generated_image_path
        ) {
            return;
        }

        $this->data['generated_image_path'] = $fresh->generated_image_path;
        $this->data['post_image_url'] = $fresh->post_image_url;
        $this->data['image_source_key'] = 'ai_generated';
        $this->data['post_image_alt'] = $this->data['post_image_alt'] ?? $fresh->post_image_alt;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['publish_mode'], $data['confirmation']);
        $data = GooglePostResource::applyImageSourceMetadata($data, $this->record);

        $currentStatus = (string) ($data['publish_status'] ?? $this->record->publish_status ?? '');
        $locked = in_array($currentStatus, [
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_SCHEDULED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_PUBLISHED,
            BundleGooglePostPublisher::STATUS_ARCHIVED,
        ], true);

        if ($locked) {
            throw ValidationException::withMessages([
                'suggested_post_text' => __('This post is already submitted, scheduled, or published and can no longer be edited.'),
            ]);
        }

        $publishMode = (string) ($this->data['publish_mode'] ?? '');

        if ($publishMode === 'schedule') {
            $data['scheduled_for'] = $this->normalizeSchedule($data);
        } elseif ($publishMode === 'publish_now') {
            $data['scheduled_for'] = null;
        }

        $data['post_image_alt'] = $data['post_image_alt'] ?? GooglePostResource::autoAltText($data);
        $data['post_type'] = $data['post_type'] ?? 'update';
        $data['language_code'] = $data['language_code'] ?? GooglePostResource::defaultLanguageCode((int) ($data['location_id'] ?? $this->record->location_id ?? 0));

        $data['publish_status'] = filled($data['suggested_post_text'] ?? null) && $this->hasImage($data)
            ? BundleGooglePostPublisher::STATUS_READY
            : BundleGooglePostPublisher::STATUS_DRAFT;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeSchedule(array $data): Carbon
    {
        if (blank($data['scheduled_for'] ?? null)) {
            throw ValidationException::withMessages([
                'scheduled_for' => __('Choose a date and time to schedule this post.'),
            ]);
        }

        $timezone = self::timezoneFor((int) $data['location_id']);
        $scheduled = Carbon::parse((string) $data['scheduled_for'], $timezone);

        if (! $scheduled->isFuture()) {
            throw ValidationException::withMessages([
                'scheduled_for' => __('Choose a future date and time in :timezone.', ['timezone' => $timezone]),
            ]);
        }

        return $scheduled->utc();
    }

    private static function timezoneFor(int $locationId): string
    {
        $timezone = Location::query()->whereKey($locationId)->value('timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : (string) config('app.timezone');
    }

    private function formTimezone(): string
    {
        $locationId = (int) ($this->data['location_id'] ?? $this->record->location_id ?? 0);

        return $locationId > 0 ? self::timezoneFor($locationId) : (string) config('app.timezone');
    }

    private function canActOnPost(): bool
    {
        return ! in_array($this->record->publish_status, [
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_SCHEDULED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_PUBLISHED,
            BundleGooglePostPublisher::STATUS_ARCHIVED,
        ], true);
    }

    private function publishRecord(string $mode, string $successTitle): void
    {
        try {
            app(BundleGooglePostPublisher::class)->publish($this->record->refresh(), $mode);
            Notification::make()->title($successTitle)->success()->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('Could not publish post.'))
                ->body(BundleGooglePostPublisher::customerFacingReason($exception))
                ->danger()
                ->send();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasImage(array $data): bool
    {
        return filled($data['post_image_url'] ?? null)
            || filled($data['generated_image_path'] ?? null)
            || filled($data['post_image_path'] ?? null)
            || $this->record->getMedia('post_image')->isNotEmpty();
    }
}
