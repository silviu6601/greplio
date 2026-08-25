<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateGooglePost extends CreateRecord
{
    protected static string $resource = GooglePostResource::class;

    public function getHeading(): string
    {
        return __('Create Google post');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;
        $data['suggestion_type'] = 'google_post';
        $data['status'] = 'suggested';
        $data['generated_at'] = now();
        $data['ai_provider'] = 'manual';
        unset($data['publish_mode'], $data['confirmation']);

        $ideaId = request()->integer('idea_id');
        $suggestionId = request()->integer('suggestion_id');

        if ($ideaId > 0) {
            $data['post_source'] = 'idea_source';
            $data['post_source_record_id'] = $ideaId;
            $idea = LocationContentIdea::query()->find($ideaId);
            if ($idea && blank($data['title'] ?? null)) {
                $data['title'] = Str::limit($idea->content, 100);
            }
        } elseif ($suggestionId > 0) {
            $source = LocationSeoSuggestion::query()->find($suggestionId);
            if ($source) {
                $data['post_source'] = self::sourceTypeFor($source->suggestion_type);
                $data['post_source_record_id'] = $source->id;
                $data['source_event_title'] = $data['source_event_title'] ?? $source->source_event_title;
                $data['source_event_date'] = $data['source_event_date'] ?? $source->source_event_date;
                $data['source_domain'] = $data['source_domain'] ?? $source->source_domain;
                if (blank($data['title'] ?? null)) {
                    $data['title'] = $source->title;
                }
            }
        }

        $data['language_code'] = $data['language_code'] ?? self::languageForLocation((int) $data['location_id']);
        $data['publish_status'] = filled($data['suggested_post_text'] ?? null) && self::hasImage($data)
            ? BundleGooglePostPublisher::STATUS_READY
            : BundleGooglePostPublisher::STATUS_DRAFT;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function hasImage(array $data): bool
    {
        return filled($data['post_image_url'] ?? null)
            || filled($data['generated_image_path'] ?? null)
            || filled($data['post_image_path'] ?? null);
    }

    private static function languageForLocation(int $locationId): string
    {
        $country = strtoupper((string) Location::query()->whereKey($locationId)->value('country'));

        return match ($country) {
            'RO' => 'ro',
            'DE' => 'de',
            'FR' => 'fr',
            'IT' => 'it',
            'ES' => 'es',
            default => 'en',
        };
    }

    private static function sourceTypeFor(string $suggestionType): string
    {
        return match ($suggestionType) {
            'local_event_content', 'event' => 'local_event',
            'seasonal_content' => 'seasonal',
            'review_driven_content' => 'review_driven',
            'offer' => 'offer',
            'product_service' => 'product_service',
            default => 'profile_opportunity',
        };
    }
}
