<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\GooglePostTextGenerator;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateGooglePost extends CreateRecord
{
    protected static string $resource = GooglePostResource::class;

    /**
     * Step 29A — the Content Idea this post is being prepared from, if any.
     * Kept as component state so the handoff survives the Livewire request.
     */
    public ?int $contentIdeaId = null;

    /**
     * Step 29C — "Generate image with AI" on a brand-new post saves the draft
     * first and then queues the durable generation for that record.
     */
    public bool $generateImageAfterCreate = false;

    public function mount(): void
    {
        parent::mount();

        $this->contentIdeaId = ($contentIdeaId = request()->integer('content_idea_id')) > 0 ? $contentIdeaId : null;

        if ($this->contentIdeaId !== null) {
            $contentIdea = ContentIdea::query()
                ->where('tenant_id', Filament::getTenant()?->id)
                ->whereKey($this->contentIdeaId)
                ->first();

            if ($contentIdea === null) {
                $this->contentIdeaId = null;
            } else {
                $this->data['location_id'] = $contentIdea->location_id;

                if (blank($this->data['title'] ?? null)) {
                    $this->data['title'] = (string) $contentIdea->title;
                }

                $this->data['language_code'] = $this->data['language_code']
                    ?? GooglePostResource::defaultLanguageCode((int) $contentIdea->location_id);
            }
        }

        $suggestionId = request()->integer('suggestion_id');

        if ($suggestionId <= 0) {
            return;
        }

        $source = LocationSeoSuggestion::query()->with('location')->find($suggestionId);

        if ($source === null || $source->location_id === null) {
            return;
        }

        $this->data['location_id'] = $source->location_id;
        $this->data['source_suggestion_id'] = $source->id;
        $this->data['source_kind'] = in_array($source->suggestion_type, ['local_event_content', 'event'], true)
            ? 'local_event'
            : 'profile_opportunity';

        if (blank($this->data['title'] ?? null)) {
            $this->data['title'] = (string) $source->title;
        }

        $copy = app(GooglePostTextGenerator::class)->sanitizeHandoffCopy($source);

        if (filled($copy)) {
            $this->data['suggested_post_text'] = $copy;
        }

        $this->data['post_type'] = $source->post_type ?? self::suggestionPostType($source);
        $this->data['language_code'] = $source->language_code ?? GooglePostResource::defaultLanguageCode((int) $source->location_id);

        if (filled($source->event_title) && $this->data['post_type'] === 'event') {
            $this->data['event_title'] = $source->event_title;
        }

        if ($source->event_start_date !== null && $this->data['post_type'] === 'event') {
            $this->data['event_start_date'] = $source->event_start_date->toDateString();
        }

        if ($source->event_end_date !== null && $this->data['post_type'] === 'event') {
            $this->data['event_end_date'] = $source->event_end_date->toDateString();
        }

        if ($this->data['post_type'] === 'offer') {
            $this->data['offer_coupon_code'] = $this->data['offer_coupon_code'] ?? $source->offer_coupon_code;
            $this->data['offer_redeem_online_url'] = $this->data['offer_redeem_online_url'] ?? $source->offer_redeem_online_url;
            $this->data['offer_terms_conditions'] = $this->data['offer_terms_conditions'] ?? $source->offer_terms_conditions;
        }

        if (filled($source->post_image_url)) {
            $this->data['post_image_url'] = $source->post_image_url;
        } elseif (filled($source->generated_image_path)) {
            $this->data['generated_image_path'] = $source->generated_image_path;
        } elseif (filled($source->post_image_path)) {
            $this->data['post_image_path'] = $source->post_image_path;
        }
    }

    private static function suggestionPostType(LocationSeoSuggestion $source): string
    {
        return match ($source->suggestion_type) {
            'offer' => 'offer',
            'event' => 'event',
            default => 'update',
        };
    }

    public function getHeading(): string
    {
        return __('Create Google post');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Write or generate the post copy, choose a photo, and review the preview before publishing.');
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(__('Save draft'));
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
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
        $this->create();
    }

    protected function getPublishAction(): Action
    {
        return Action::make('publishToGoogle')
            ->label(__('Publish to Google'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(__('Publish to Google?'))
            ->modalContent(fn (): HtmlString => new HtmlString(GooglePostResource::publishConfirmationHtml($this->data, null)))
            ->modalSubmitActionLabel(__('Publish to Google'))
            ->action(function (): void {
                $this->publishToGoogle();
            });
    }

    public function publishToGoogle(): void
    {
        $this->data['publish_mode'] = 'publish_now';
        $this->create();
    }

    /**
     * Step 29C — the image provider needs minutes per attempt, so generation
     * never runs inline in a Livewire request. Save the draft, queue the job and
     * let the editor's existing progress/refresh behaviour show the result.
     */
    public function saveDraftAndGenerateImage(): void
    {
        $lock = GooglePostResource::generationLock('google-post-image');

        if (! $lock->get()) {
            Notification::make()
                ->title(__('Generation already in progress.'))
                ->body(__('Please wait a moment and try again.'))
                ->warning()
                ->send();

            return;
        }

        $this->data['publish_mode'] = 'draft';
        $this->generateImageAfterCreate = true;
        $this->create();
    }

    protected function getRedirectUrl(): string
    {
        if ($this->generateImageAfterCreate && $this->record !== null) {
            return GooglePostResource::getUrl('edit', ['record' => $this->record]);
        }

        return parent::getRedirectUrl();
    }

    /**
     * Livewire poll target for async image generation on an existing record
     * (the create page only reaches this after a draft has been saved).
     */
    public function refreshGooglePostImageGeneration(): void
    {
        $recordId = (int) ($this->data['id'] ?? 0);
        if ($recordId <= 0) {
            return;
        }

        $fresh = LocationSeoSuggestion::query()->find($recordId);
        if (
            $fresh === null
            || blank($fresh->generated_image_path)
            || ($this->data['generated_image_path'] ?? null) === $fresh->generated_image_path
        ) {
            return;
        }

        $this->data['generated_image_path'] = $fresh->generated_image_path;
        $this->data['post_image_url'] = $fresh->post_image_url;
        $this->data['image_source_key'] = 'ai_generated';
    }

    protected function afterCreate(): void
    {
        /*
         * Step 29C — "Generate image with AI" on a new post: the draft now
         * exists, so the durable generation can be queued for it. The customer
         * lands on the editor, where the existing progress overlay and refresh
         * show the generated image.
         */
        if ($this->generateImageAfterCreate) {
            app(GooglePostImageGenerationService::class)->startForPost(
                $this->record,
                (int) (Filament::auth()->id() ?? 0) ?: null,
            );

            Notification::make()
                ->title(__('Draft saved. Image generation started.'))
                ->body(__('Generating image… this may take a couple of minutes. You can leave this page.'))
                ->info()
                ->send();
        }

        $manager = is_array($this->record->metadata['manager'] ?? null) ? $this->record->metadata['manager'] : [];
        if (($manager['image']['image_source'] ?? null) === null && $this->record->getMedia('post_image')->isNotEmpty()) {
            $image = is_array($manager['image'] ?? null) ? $manager['image'] : [];
            $image['image_source'] = 'customer_upload';
            $image['image_context_status'] = $image['image_context_status'] ?? 'CURRENT';
            $manager['image'] = $image;
            $metadata = is_array($this->record->metadata) ? $this->record->metadata : [];
            $metadata['manager'] = $manager;
            $this->record->forceFill(['metadata' => $metadata])->save();
        }

        // Step 24H.4 — one row, one owner. When a post is prepared from a
        // suggestion, Google Posts owns that opportunity from now on, so the
        // source suggestion leaves the Suggestions opportunity queue.
        $sourceSuggestionId = (int) ($this->record->post_source_record_id ?? 0);

        if ($sourceSuggestionId > 0 && $sourceSuggestionId !== (int) $this->record->getKey()) {
            $source = LocationSeoSuggestion::query()
                ->where('tenant_id', $this->record->tenant_id)
                ->whereKey($sourceSuggestionId)
                ->first();

            if ($source !== null && $source->suggestion_type !== 'google_post') {
                $metadata = is_array($source->metadata) ? $source->metadata : [];

                if (($metadata['prepared_as_post_id'] ?? null) === null) {
                    $metadata['prepared_as_post_id'] = (int) $this->record->getKey();
                    $source->forceFill(['metadata' => $metadata])->save();
                }
            }
        }

        /*
         * Step 29A — a post prepared from a Content Idea retires that idea from
         * "what to post next" and keeps the link, so the same opportunity never
         * appears as two unrelated customer tasks.
         */
        $contentIdeaId = (int) ($this->contentIdeaId ?? 0);

        if ($contentIdeaId > 0) {
            $contentIdea = ContentIdea::query()
                ->where('tenant_id', Filament::getTenant()?->id)
                ->whereKey($contentIdeaId)
                ->first();

            if ($contentIdea !== null && $contentIdea->status !== ContentIdea::STATUS_USED) {
                app(ContentOpportunityMaterializer::class)->markPrepared($contentIdea, (int) $this->record->getKey());
            }
        }

        $publishMode = (string) ($this->data['publish_mode'] ?? 'draft');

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
        $data = GooglePostResource::applyImageSourceMetadata($data, null);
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

        /*
         * Step 29B — the post keeps the Content Idea it was prepared from, so
         * the copy writer receives the approved strategy brief instead of
         * rediscovering the topic. Step 29C fixed this branch: the trailing
         * "manual" fallback used to overwrite the Content Idea provenance.
         */
        if (($contentIdeaId = (int) ($this->contentIdeaId ?? 0)) > 0) {
            $data['post_source'] = 'content_idea';
            $data['post_source_record_id'] = $contentIdeaId;
        } elseif ($ideaId > 0) {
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
            $source = LocationSeoSuggestion::query()->with('location')->find($suggestionId);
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
                    $data['suggested_post_text'] = app(GooglePostTextGenerator::class)->sanitizeHandoffCopy($source);
                }
            }
        } else {
            $data['post_source'] = 'manual';
        }

        if (blank($data['title'] ?? null)) {
            $derivedTitle = trim((string) Str::limit((string) ($data['suggested_post_text'] ?? ''), 100, ''));
            $data['title'] = filled($derivedTitle) ? $derivedTitle : 'Google post update';
        }

        $data['post_type'] = $data['post_type'] ?? 'update';
        $data['language_code'] = $data['language_code'] ?? GooglePostResource::defaultLanguageCode((int) $data['location_id']);
        $data['post_image_alt'] = $data['post_image_alt'] ?? GooglePostResource::autoAltText($data);

        $publishMode = (string) ($this->data['publish_mode'] ?? 'draft');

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

    private function formTimezone(): string
    {
        $locationId = (int) ($this->data['location_id'] ?? 0);

        return $locationId > 0 ? self::timezoneFor($locationId) : (string) config('app.timezone');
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
