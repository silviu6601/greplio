<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Services\Greplio\BundleGooglePostPublisher;
use Filament\Resources\Pages\EditRecord;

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

        if (! in_array($data['publish_status'] ?? $this->record->publish_status, [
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
    private function hasImage(array $data): bool
    {
        return filled($data['post_image_url'] ?? null)
            || filled($data['generated_image_path'] ?? null)
            || filled($data['post_image_path'] ?? null)
            || $this->record->getMedia('post_image')->isNotEmpty();
    }
}
