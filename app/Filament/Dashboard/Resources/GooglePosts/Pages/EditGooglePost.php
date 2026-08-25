<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Services\Greplio\BundleGooglePostPublisher;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class EditGooglePost extends EditRecord
{
    protected static string $resource = GooglePostResource::class;

    public function getHeading(): string
    {
        return __('Review & edit Google post');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['publish_mode'], $data['confirmation']);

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

        $publishMode = (string) ($this->data['publish_mode'] ?? 'publish_now');

        if ($publishMode === 'schedule') {
            $data['scheduled_for'] = $this->normalizeSchedule($data);
        } else {
            $data['scheduled_for'] = null;
        }

        if (! in_array($currentStatus, [
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_SCHEDULED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_PUBLISHED,
            BundleGooglePostPublisher::STATUS_ARCHIVED,
        ], true)) {
            $data['publish_status'] = filled($data['suggested_post_text'] ?? null) && $this->hasImage($data)
                ? BundleGooglePostPublisher::STATUS_READY
                : BundleGooglePostPublisher::STATUS_DRAFT;
        }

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
