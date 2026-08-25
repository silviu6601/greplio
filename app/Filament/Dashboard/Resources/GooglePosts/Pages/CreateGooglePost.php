<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateGooglePost extends CreateRecord
{
    protected static string $resource = GooglePostResource::class;

    public function getHeading(): string
    {
        return __('Create Google post');
    }

    protected function afterCreate(): void
    {
        $publishMode = (string) ($this->data['publish_mode'] ?? 'publish_now');

        if (! in_array($publishMode, ['publish_now', 'schedule'], true)) {
            return;
        }

        if ($publishMode === 'schedule' && $this->record->scheduled_for === null) {
            return;
        }

        try {
            app(BundleGooglePostPublisher::class)->publish(
                $this->record->refresh(),
                $publishMode === 'schedule' ? 'schedule' : 'now',
            );

            Notification::make()
                ->title($publishMode === 'schedule' ? __('Post scheduled for Google.') : __('Post submitted to Google publishing.'))
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('Could not publish post.'))
                ->body(BundleGooglePostPublisher::customerFacingReason($exception))
                ->danger()
                ->send();
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;
        $data['suggestion_type'] = 'google_post';
        $data['status'] = 'suggested';
        $data['generated_at'] = now();
        $data['ai_provider'] = 'manual';
        $data['priority'] = $data['priority'] ?? 'medium';
        $data['summary'] = $data['summary'] ?? Str::limit((string) ($data['suggested_post_text'] ?? $data['title'] ?? ''), 500);
        unset($data['publish_mode'], $data['confirmation']);

        $ideaId = request()->integer('idea_id');
        $suggestionId = request()->integer('suggestion_id');
        $sourceKind = (string) ($this->data['source_kind'] ?? 'manual');
        $selectedIdeaId = (int) ($this->data['source_idea_id'] ?? 0);
        $selectedSuggestionId = (int) ($this->data['source_suggestion_id'] ?? 0);

        if ($selectedIdeaId > 0) {
            $ideaId = $selectedIdeaId;
        }

        if ($selectedSuggestionId > 0) {
            $suggestionId = $selectedSuggestionId;
        }

        if ($ideaId > 0) {
            $data['post_source'] = 'idea_source';
            $data['post_source_record_id'] = $ideaId;
            $idea = LocationContentIdea::query()->find($ideaId);
            if ($idea) {
                $data['location_id'] = $idea->location_id;
            }
            if ($idea && blank($data['title'] ?? null)) {
                $data['title'] = Str::limit($idea->content, 100);
            }
        } elseif ($suggestionId > 0) {
            $source = LocationSeoSuggestion::query()->find($suggestionId);
            if ($source) {
                $data['post_source'] = $sourceKind === 'local_event'
                    ? 'local_event'
                    : self::sourceTypeFor($source->suggestion_type);
                $data['post_source_record_id'] = $source->id;
                $data['location_id'] = $source->location_id;
                $data['source_event_title'] = $data['source_event_title'] ?? $source->source_event_title;
                $data['source_event_date'] = $data['source_event_date'] ?? $source->source_event_date;
                $data['source_domain'] = $data['source_domain'] ?? $source->source_domain;
                if (blank($data['title'] ?? null)) {
                    $data['title'] = $source->title;
                }
                if (blank($data['suggested_post_text'] ?? null)) {
                    $data['suggested_post_text'] = $source->suggested_post_text;
                }
            }
        } else {
            $data['post_source'] = 'manual';
        }

        $data['language_code'] = $data['language_code'] ?? self::languageForLocation((int) $data['location_id']);

        $publishMode = (string) ($this->data['publish_mode'] ?? 'publish_now');

        if ($publishMode === 'schedule') {
            $data['scheduled_for'] = $this->normalizeSchedule($data);
        } else {
            $data['scheduled_for'] = null;
        }

        $data['publish_status'] = filled($data['suggested_post_text'] ?? null) && self::hasImage($data)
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
