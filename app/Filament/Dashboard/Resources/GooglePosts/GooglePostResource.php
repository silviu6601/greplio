<?php

namespace App\Filament\Dashboard\Resources\GooglePosts;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleMediaLibraryService;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\Greplio\VerifiedGooglePostImageService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class GooglePostResource extends Resource
{
    protected static ?string $model = LocationSeoSuggestion::class;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Location & source'))
                ->compact()
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->searchable()
                        ->required()
                        ->live()
                        ->default(fn (): ?int => self::requestedLocationId())
                        ->afterStateUpdated(function (Set $set, Get $get, ?int $state): void {
                            if ($state === null) {
                                return;
                            }

                            self::applyLocationDefaults($set, $get, $state);
                        })
                        ->columnSpanFull(),
                    Placeholder::make('source_context')
                        ->label(__('Based on'))
                        ->content(fn (Get $get, ?LocationSeoSuggestion $record): string => self::sourceContext($get, $record))
                        ->columnSpanFull(),
                    Select::make('source_kind')
                        ->label(__('Start from'))
                        ->options([
                            'manual' => __('Manual'),
                            'idea_source' => __('Your idea'),
                            'profile_opportunity' => __('Greplio suggestion'),
                            'local_event' => __('Local opportunity'),
                        ])
                        ->default(fn (): string => self::requestedSourceKind())
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (?LocationSeoSuggestion $record): bool => $record === null)
                        ->columnSpanFull(),
                    Select::make('source_idea_id')
                        ->label(__('Idea'))
                        ->options(fn (): array => self::ideaOptions())
                        ->searchable()
                        ->live()
                        ->dehydrated(false)
                        ->default(fn (): ?int => request()->integer('idea_id') ?: null)
                        ->visible(fn (Get $get, ?LocationSeoSuggestion $record): bool => $record === null && $get('source_kind') === 'idea_source')
                        ->afterStateUpdated(function (Set $set, Get $get, ?int $state): void {
                            $idea = $state > 0 ? LocationContentIdea::query()->find($state) : null;
                            if ($idea === null) {
                                return;
                            }
                            $set('location_id', $idea->location_id);
                            if (blank($get('title'))) {
                                $set('title', Str::limit((string) $idea->content, 100));
                            }
                            $photo = $idea->getFirstMediaUrl('idea_photos');
                            if (filled($photo) && blank($get('post_image_url')) && blank($get('generated_image_path'))) {
                                $set('post_image_url', $photo);
                            }
                            self::applyLocationDefaults($set, $get, $idea->location_id);
                        })
                        ->columnSpanFull(),
                    Select::make('source_suggestion_id')
                        ->label(__('Suggestion'))
                        ->options(fn (Get $get): array => self::suggestionOptions((string) $get('source_kind')))
                        ->searchable()
                        ->live()
                        ->dehydrated(false)
                        ->default(fn (): ?int => request()->integer('suggestion_id') ?: null)
                        ->visible(fn (Get $get, ?LocationSeoSuggestion $record): bool => $record === null && in_array($get('source_kind'), ['profile_opportunity', 'local_event'], true))
                        ->afterStateUpdated(function (Set $set, Get $get, ?int $state): void {
                            $source = $state > 0 ? LocationSeoSuggestion::query()->with('location')->find($state) : null;
                            if ($source === null) {
                                return;
                            }
                            $set('location_id', $source->location_id);
                            if (blank($get('title'))) {
                                $set('title', (string) $source->title);
                            }
                            if (blank($get('suggested_post_text')) && filled($source->suggested_post_text)) {
                                $set('suggested_post_text', app(GooglePostTextGenerator::class)->sanitizeHandoffCopy($source));
                            }
                            self::applyLocationDefaults($set, $get, $source->location_id);
                        })
                        ->columnSpanFull(),
                    Placeholder::make('verify_warning')
                        ->label(__('Needs verification'))
                        ->content(fn (Get $get): ?string => self::verifyWarning($get))
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => filled(self::verifyWarning($get))),
                ])
                ->columnSpanFull(),
            Section::make(__('Post'))
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])
                        ->schema([
                            Select::make('post_type')
                                ->label(__('Post type'))
                                ->options([
                                    'update' => __('Update'),
                                    'event' => __('Event'),
                                    'offer' => __('Offer'),
                                ])
                                ->default('update')
                                ->live()
                                ->required(),
                            Select::make('language_code')
                                ->label(__('Language'))
                                ->options([
                                    'en' => 'English',
                                    'ro' => 'Română',
                                    'de' => 'Deutsch',
                                    'fr' => 'Français',
                                    'it' => 'Italiano',
                                    'es' => 'Español',
                                ])
                                ->default(fn (): ?string => self::requestedLanguageCode())
                                ->live(),
                        ]),
                    Textarea::make('suggested_post_text')
                        ->label(__('Post text'))
                        ->rows(9)
                        ->maxLength(1500)
                        ->live(debounce: 500)
                        ->helperText(__('Write or edit the post copy. Review it carefully before publishing.'))
                        ->columnSpanFull(),
                    Actions::make([
                        Action::make('generateText')
                            ->label(__('Generate text with AI'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->visible(fn (Get $get): bool => blank($get('suggested_post_text')))
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                self::runTextGeneration($get, $set, $record, improve: false);
                            }),
                        Action::make('regenerateText')
                            ->label(__('Regenerate'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->visible(fn (Get $get): bool => filled($get('suggested_post_text')))
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                self::runTextGeneration($get, $set, $record, improve: false);
                            }),
                        Action::make('improveText')
                            ->label(__('Improve'))
                            ->icon('heroicon-o-pencil-square')
                            ->color('gray')
                            ->visible(fn (Get $get): bool => filled($get('suggested_post_text')))
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                self::runTextGeneration($get, $set, $record, improve: true);
                            }),
                    ])
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Event details'))
                ->schema([
                    TextInput::make('event_title')->label(__('Event title'))->maxLength(58)->live()->helperText(__('Google allows up to 58 characters.')),
                    DateTimePicker::make('event_start_date')->label(__('Event start'))->live(),
                    DateTimePicker::make('event_end_date')->label(__('Event end'))->live(),
                ])
                ->columns(['default' => 1, 'sm' => 3])
                ->visible(fn (Get $get): bool => $get('post_type') === 'event')
                ->columnSpanFull(),
            Section::make(__('Offer details'))
                ->schema([
                    TextInput::make('offer_coupon_code')->label(__('Coupon code'))->maxLength(58)->live()->helperText(__('Google allows up to 58 characters.')),
                    TextInput::make('offer_redeem_online_url')->label(__('Redeem online URL'))->url()->live(),
                    Textarea::make('offer_terms_conditions')->label(__('Terms & conditions'))->rows(2)->maxLength(1500)->live(),
                ])
                ->columns(['default' => 1, 'sm' => 2])
                ->visible(fn (Get $get): bool => $get('post_type') === 'offer')
                ->columnSpanFull(),
            Section::make(__('Photo'))
                ->schema([
                    Placeholder::make('photo_preview')
                        ->label(__('Selected photo'))
                        ->content(fn (Get $get, ?LocationSeoSuggestion $record): HtmlString => self::photoPreview($get, $record))
                        ->columnSpanFull(),
                    Actions::make([
                        Action::make('regenerateImage')
                            ->label(__('Regenerate'))
                            ->icon('heroicon-o-arrow-path')
                            ->color('gray')
                            ->visible(fn (Get $get): bool => filled($get('generated_image_path')))
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                self::runImageGeneration($get, $set, $record);
                            }),
                        Action::make('removeImage')
                            ->label(__('Remove'))
                            ->icon('heroicon-o-trash')
                            ->color('gray')
                            ->requiresConfirmation()
                            ->visible(fn (Get $get): bool => filled($get('post_image_url')) || filled($get('generated_image_path')))
                            ->action(function (Set $set): void {
                                $set('post_image', []);
                                $set('post_image_url', null);
                                $set('generated_image_path', null);
                                $set('image_source_key', null);
                                $set('image_media_id', null);
                            }),
                    ])
                        ->columnSpanFull(),
                    SpatieMediaLibraryFileUpload::make('post_image')
                        ->label(__('Upload photo'))
                        ->collection('post_image')
                        ->image()
                        ->imageEditor()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(5120)
                        ->rules([
                            static function (): Closure {
                                return static function (string $attribute, mixed $value, Closure $fail): void {
                                    $keys = is_array($value) ? $value : [];

                                    foreach ($keys as $key) {
                                        if (! is_string($key) || $key === '') {
                                            continue;
                                        }

                                        $disk = (string) (config('livewire.temporary_file_upload.disk') ?: config('filesystems.default'));
                                        $path = Storage::disk($disk)->path('livewire-tmp/'.$key);

                                        if (! is_file($path)) {
                                            continue;
                                        }

                                        $size = @getimagesize($path);

                                        if (is_array($size) && ((int) $size[0] < 250 || (int) $size[1] < 250)) {
                                            $fail('Google requires an image at least 250 × 250 pixels.');

                                            return;
                                        }
                                    }
                                };
                            },
                        ])
                        ->helperText(__('JPEG, PNG or WebP · max 5 MB · min 250 × 250'))
                        ->columnSpanFull(),
                    Actions::make([
                        Action::make('generateImage')
                            ->label(__('Generate image with AI'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->visible(fn (Get $get): bool => blank($get('generated_image_path')))
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                self::runImageGeneration($get, $set, $record);
                            }),
                    ])
                        ->columnSpanFull(),
                    Select::make('source_photo_id')
                        ->label(__('Choose source photo'))
                        ->placeholder(__('Select a photo attached to your idea'))
                        ->options(fn (Get $get): array => self::sourcePhotoOptions((int) ($get('source_idea_id') ?? 0)))
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => $get('source_kind') === 'idea_source' && $get('source_idea_id') !== null)
                        ->afterStateUpdated(function (Set $set, Get $get, ?int $state): void {
                            $idea = (int) ($get('source_idea_id') ?? 0) > 0 ? LocationContentIdea::query()->find((int) $get('source_idea_id')) : null;
                            if ($idea === null || $state === null) {
                                return;
                            }
                            $media = $idea->getMedia('idea_photos')->firstWhere('id', $state);
                            if ($media !== null) {
                                $set('post_image_url', $media->getUrl());
                                if (blank($get('post_image_alt'))) {
                                    $set('post_image_alt', $idea->content);
                                }
                            }
                        })
                        ->columnSpanFull(),
                    Select::make('library_image_id')
                        ->label(__('Choose from my images'))
                        ->placeholder(__('Business or location images approved for posts'))
                        ->options(fn (Get $get): array => app(GoogleMediaLibraryService::class)->postPickerOptions(
                            Filament::getTenant(),
                            self::locationFor((int) $get('location_id')),
                        ))
                        ->searchable()
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => (int) ($get('location_id') ?? 0) > 0)
                        ->afterStateUpdated(function (Get $get, Set $set, ?int $state): void {
                            if ($state === null || $state <= 0) {
                                return;
                            }
                            $media = Media::query()->find($state);
                            if ($media === null) {
                                return;
                            }
                            $allowed = app(GoogleMediaLibraryService::class)
                                ->approvedFor(Filament::getTenant(), self::locationFor((int) $get('location_id')))
                                ->firstWhere('id', $state);
                            if ($allowed === null) {
                                return;
                            }
                            $set('post_image_url', $media->getUrl());
                            $set('post_image_path', null);
                            $set('generated_image_path', null);
                            $set('image_source_key', $media->model_type === Location::class ? 'location_image' : 'business_image');
                            $set('image_media_id', (int) $media->id);
                            $set('post_image_alt', Str::limit((string) ($media->getCustomProperty('alt') ?: $get('title') ?? 'Greplio image'), 255));
                        })
                        ->columnSpanFull(),
                    TextInput::make('post_image_url')
                        ->hidden()
                        ->url()
                        ->dehydratedWhenHidden()
                        ->default(fn (): ?string => self::requestedIdeaPhotoUrl()),
                    TextInput::make('generated_image_path')
                        ->hidden()
                        ->dehydratedWhenHidden(),
                    TextInput::make('image_source_key')
                        ->hidden()
                        ->dehydratedWhenHidden(),
                    TextInput::make('image_media_id')
                        ->hidden()
                        ->dehydratedWhenHidden(),
                ])
                ->columnSpanFull(),
            Section::make(__('Call to action'))
                ->schema([
                    Select::make('cta_type')
                        ->label(__('Call to action'))
                        ->options([
                            'BOOK' => __('Book'),
                            'ORDER' => __('Order'),
                            'SHOP' => __('Shop'),
                            'LEARN_MORE' => __('Learn more'),
                            'SIGN_UP' => __('Sign up'),
                            'CALL' => __('Call'),
                        ])
                        ->placeholder(__('Add call to action'))
                        ->live(),
                    TextInput::make('cta_url')
                        ->label(__('URL'))
                        ->url()
                        ->required(fn (Get $get): bool => filled($get('cta_type')))
                        ->visible(fn (Get $get): bool => filled($get('cta_type')))
                        ->helperText(__('Google shows this button only with a valid URL.')),
                ])
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull(),
            Section::make(__('Advanced'))
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextInput::make('title')
                        ->label(__('Internal title'))
                        ->maxLength(120)
                        ->helperText(__('Used internally to identify the post. Google does not display it as post copy.'))
                        ->default(fn (): ?string => self::requestedTitle()),
                    TextInput::make('post_image_alt')
                        ->label(__('Image description (alt text)'))
                        ->maxLength(255)
                        ->helperText(__('Used for accessibility; auto-filled from the post where possible.')),
                ])
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull(),
            TextInput::make('post_image_path')->hidden()->dehydratedWhenHidden(),
            TextInput::make('publish_mode')->hidden()->default('draft')->dehydratedWhenHidden(),
            TextInput::make('scheduled_for')->hidden()->dehydratedWhenHidden(),
            Section::make(__('Preview'))
                ->schema([
                    Placeholder::make('preview')
                        ->content(fn (Get $get, ?LocationSeoSuggestion $record): HtmlString => self::previewCard($get, $record)),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('image_thumb')
                    ->label(__('Image'))
                    ->state(fn (LocationSeoSuggestion $record): ?string => self::postImageUrl($record))
                    ->formatStateUsing(fn (?string $state): HtmlString => $state
                        ? new HtmlString('<img src="'.e($state).'" alt="" class="h-12 w-12 rounded-lg object-cover border border-gray-200 dark:border-gray-800" />')
                        : new HtmlString('<span class="text-gray-400 dark:text-gray-600">—</span>')),
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('suggested_post_text')
                    ->label(__('Post preview'))
                    ->limit(90)
                    ->searchable(),
                TextColumn::make('source_label')
                    ->label(__('Source'))
                    ->state(fn (LocationSeoSuggestion $record): string => $record->customerSourceLabel()),
                TextColumn::make('publish_status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::customerStatusLabel($state))
                    ->color(fn (?string $state): string => self::customerStatusColor($state)),
                TextColumn::make('next_date')
                    ->label(__('Date'))
                    ->state(function (LocationSeoSuggestion $record): ?string {
                        if ($record->publish_status === BundleGooglePostPublisher::STATUS_PUBLISHED) {
                            return $record->published_at?->timezone(self::recordTimezone($record))->toDayDateTimeString();
                        }

                        if ($record->scheduled_for !== null) {
                            return $record->scheduled_for->timezone(self::recordTimezone($record))->toDayDateTimeString();
                        }

                        return null;
                    })
                    ->placeholder(__('—')),
                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('view')
                    ->label(__('View'))
                    ->options([
                        'active' => __('Active posts'),
                        'drafts' => __('Drafts'),
                        'ready' => __('Ready to publish'),
                        'scheduled' => __('Scheduled'),
                        'published' => __('Published'),
                        'needs_attention' => __('Needs attention'),
                        'all' => __('All'),
                    ])
                    ->default('active')
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? 'active';

                        match ($value) {
                            'drafts' => $query->whereIn('publish_status', [null, BundleGooglePostPublisher::STATUS_DRAFT]),
                            'ready' => $query->where('publish_status', BundleGooglePostPublisher::STATUS_READY),
                            'scheduled' => $query->where('publish_status', BundleGooglePostPublisher::STATUS_SCHEDULED),
                            'published' => $query->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED),
                            'needs_attention' => $query->whereIn('publish_status', [
                                BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
                                BundleGooglePostPublisher::STATUS_REJECTED,
                                BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE,
                            ]),
                            'all' => $query,
                            default => $query->whereNotIn('publish_status', [
                                BundleGooglePostPublisher::STATUS_PUBLISHED,
                                BundleGooglePostPublisher::STATUS_ARCHIVED,
                            ]),
                        };
                    }),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(fn (LocationSeoSuggestion $record): string => self::primaryActionLabel($record))
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (LocationSeoSuggestion $record): string => static::getUrl('edit', ['record' => $record])),
                ActionGroup::make([
                    Action::make('schedulePost')
                        ->label(__('Schedule'))
                        ->icon('heroicon-o-calendar-days')
                        ->visible(fn (LocationSeoSuggestion $record): bool => self::canPublish($record))
                        ->schema([
                            DateTimePicker::make('scheduled_for')
                                ->label(__('Schedule for'))
                                ->seconds(false)
                                ->helperText(fn (LocationSeoSuggestion $record): string => __('Times are in :timezone, the location local time.', ['timezone' => self::recordTimezone($record)]))
                                ->required(),
                        ])
                        ->action(function (LocationSeoSuggestion $record, array $data, BundleGooglePostPublisher $publisher): void {
                            $timezone = self::recordTimezone($record);
                            $scheduledFor = Carbon::parse($data['scheduled_for'], $timezone);

                            if (! $scheduledFor->isFuture()) {
                                Notification::make()->title(__('Could not schedule post.'))->body(__('Choose a future date and time to schedule this post.'))->danger()->send();

                                return;
                            }

                            $record->update(['scheduled_for' => $scheduledFor->utc()]);

                            try {
                                $publisher->publish($record->refresh(), 'schedule');
                                Notification::make()->title(__('Post scheduled for Google.'))->success()->send();
                            } catch (\Throwable $exception) {
                                Notification::make()->title(__('Could not schedule post.'))->body(BundleGooglePostPublisher::customerFacingReason($exception))->danger()->send();
                            }
                        }),
                    Action::make('checkStatus')
                        ->label(__('Check status'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('gray')
                        ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->provider_post_id))
                        ->action(function (LocationSeoSuggestion $record, BundleGooglePostPublisher $publisher): void {
                            try {
                                $post = $publisher->reconcile($record);
                                Notification::make()->title(__('Status updated.'))->body(self::customerStatusLabel($post->publish_status))->success()->send();
                            } catch (\Throwable $exception) {
                                Notification::make()->title(__('Status could not be checked.'))->body(BundleGooglePostPublisher::customerFacingReason($exception))->danger()->send();
                            }
                        }),
                    Action::make('archive')
                        ->label(__('Archive'))
                        ->icon('heroicon-o-archive-box')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->visible(fn (LocationSeoSuggestion $record): bool => $record->publish_status !== BundleGooglePostPublisher::STATUS_ARCHIVED
                            && $record->publish_status !== BundleGooglePostPublisher::STATUS_PUBLISHED)
                        ->action(function (LocationSeoSuggestion $record): void {
                            $record->update(['publish_status' => BundleGooglePostPublisher::STATUS_ARCHIVED]);
                        }),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->emptyStateHeading(__('No Google posts yet'))
            ->emptyStateDescription(__('Create a post from an idea, an opportunity, or from scratch.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereIn('suggestion_type', LocationSeoSuggestion::POST_TYPES)
            ->with(['location', 'eventOpportunity', 'sourceIdea'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGooglePosts::route('/'),
            'create' => CreateGooglePost::route('/create'),
            'edit' => EditGooglePost::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth');
    }

    public static function getNavigationLabel(): string
    {
        return __('Google Posts');
    }

    public static function getModelLabel(): string
    {
        return __('Google Post');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Google Posts');
    }

    public static function canPublish(LocationSeoSuggestion $record): bool
    {
        return filled($record->suggested_post_text)
            && filled(self::postImageUrl($record))
            && ! in_array($record->publish_status, [
                BundleGooglePostPublisher::STATUS_SUBMITTED,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_PUBLISHING,
                BundleGooglePostPublisher::STATUS_PUBLISHED,
                BundleGooglePostPublisher::STATUS_ARCHIVED,
            ], true);
    }

    public static function customerStatusLabel(?string $state): string
    {
        return match ($state) {
            BundleGooglePostPublisher::STATUS_DRAFT, null => __('Draft'),
            BundleGooglePostPublisher::STATUS_READY => __('Ready to publish'),
            BundleGooglePostPublisher::STATUS_SCHEDULED => __('Scheduled'),
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE => __('Publishing'),
            BundleGooglePostPublisher::STATUS_PUBLISHED => __('Published'),
            BundleGooglePostPublisher::STATUS_REJECTED,
            BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
            BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE => __('Needs attention'),
            BundleGooglePostPublisher::STATUS_ARCHIVED => __('Archived'),
            default => __('Draft'),
        };
    }

    public static function customerStatusColor(?string $state): string
    {
        return match ($state) {
            BundleGooglePostPublisher::STATUS_PUBLISHED => 'success',
            BundleGooglePostPublisher::STATUS_READY => 'success',
            BundleGooglePostPublisher::STATUS_SCHEDULED => 'info',
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE => 'info',
            BundleGooglePostPublisher::STATUS_REJECTED,
            BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
            BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE => 'danger',
            BundleGooglePostPublisher::STATUS_ARCHIVED => 'gray',
            default => 'gray',
        };
    }

    public static function postImageUrl(LocationSeoSuggestion $record): ?string
    {
        $media = $record->getMedia('post_image')->first();
        if ($media !== null) {
            return $media->getUrl();
        }

        if (filled($record->generated_image_path)) {
            return Storage::disk('public')->url((string) $record->generated_image_path);
        }

        if (filled($record->post_image_url)) {
            return $record->post_image_url;
        }

        if (filled($record->post_image_path)) {
            return Storage::disk('public')->url((string) $record->post_image_path);
        }

        return null;
    }

    /**
     * Resolve the currently selected image for previews and confirmations:
     * AI-generated file, stored URL/path, saved media, or a pending upload.
     *
     * @param  array<string, mixed>  $data
     */
    public static function selectedImageUrlFromData(array $data, ?LocationSeoSuggestion $record): ?string
    {
        if (filled($data['generated_image_path'] ?? null)) {
            return Storage::disk('public')->url((string) $data['generated_image_path']);
        }

        if (filled($data['post_image_url'] ?? null)) {
            return (string) $data['post_image_url'];
        }

        if (filled($data['post_image_path'] ?? null)) {
            return Storage::disk('public')->url((string) $data['post_image_path']);
        }

        $media = $record?->getMedia('post_image')->first();
        if ($media !== null) {
            return $media->getUrl();
        }

        $uploads = $data['post_image'] ?? [];

        if (is_array($uploads)) {
            foreach ([array_keys($uploads), array_values($uploads)] as $candidates) {
                foreach ($candidates as $candidate) {
                    if (! is_string($candidate) || ! str_starts_with($candidate, 'livewire-tmp/')) {
                        continue;
                    }

                    try {
                        return URL::temporarySignedRoute('livewire.preview-file', now()->addMinutes(30), ['filename' => $candidate]);
                    } catch (\Throwable) {
                        // Route unavailable (e.g. unit tests without Livewire routes).
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function selectedImageUrlFromGet(Get $get, ?LocationSeoSuggestion $record): ?string
    {
        return self::selectedImageUrlFromData([
            'generated_image_path' => $get('generated_image_path'),
            'post_image_url' => $get('post_image_url'),
            'post_image_path' => $get('post_image_path'),
            'post_image' => $get('post_image'),
        ], $record);
    }

    public static function defaultLanguageCode(int $locationId): string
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

    /**
     * Derive a safe alt-text value from post context when the customer left
     * the optional field blank.
     *
     * @param  array<string, mixed>  $data
     */
    public static function autoAltText(array $data): ?string
    {
        $source = $data['post_image_alt'] ?? $data['title'] ?? $data['suggested_post_text'] ?? '';

        return blank($source) ? null : Str::limit((string) $source, 255);
    }

    private static function requestedLanguageCode(): ?string
    {
        $locationId = self::requestedLocationId();

        return $locationId === null ? null : self::defaultLanguageCode($locationId);
    }

    private static function applyLocationDefaults(Set $set, Get $get, int $locationId): void
    {
        if (blank($get('language_code'))) {
            $set('language_code', self::defaultLanguageCode($locationId));
        }
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function sourceContext(Get $get, ?LocationSeoSuggestion $record): string
    {
        if ($record !== null) {
            $label = $record->customerSourceLabel();
            $detail = self::recordSourceDetail($record);

            return $detail === null ? $label : $label.' — '.$detail;
        }

        $kind = (string) ($get('source_kind') ?? 'manual');

        if ($kind === 'idea_source' && $get('source_idea_id') !== null) {
            $idea = LocationContentIdea::query()->find((int) $get('source_idea_id'));

            return $idea
                ? __('Your idea — :content', ['content' => Str::limit((string) $idea->content, 160)])
                : __('Your idea');
        }

        if (in_array($kind, ['profile_opportunity', 'local_event'], true) && $get('source_suggestion_id') !== null) {
            $suggestion = LocationSeoSuggestion::query()->find((int) $get('source_suggestion_id'));

            if ($suggestion !== null) {
                $detail = (string) ($suggestion->summary ?: $suggestion->reason ?: $suggestion->suggested_post_text);

                return $kind === 'local_event'
                    ? __('Local opportunity — :content', ['content' => Str::limit($detail, 160)])
                    : __('Greplio suggestion — :content', ['content' => Str::limit($detail, 160)]);
            }
        }

        return __('Created from scratch');
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function runTextGeneration(Get $get, Set $set, ?LocationSeoSuggestion $record, bool $improve): void
    {
        $lock = self::generationLock('google-post-text');
        if (! $lock->get()) {
            Notification::make()
                ->title(__('Generation already in progress.'))
                ->body(__('Please wait a moment and try again.'))
                ->warning()
                ->send();

            return;
        }

        $post = self::workingPost($record, $get);

        if ($improve) {
            $post->suggested_post_text = $get('suggested_post_text');
        }

        try {
            $result = app(GooglePostTextGenerator::class)->generate($post);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__('Could not generate text.'))
                ->body(GooglePostTextGenerator::customerFacingReason($exception))
                ->danger()
                ->send();

            return;
        } finally {
            $lock->release();
        }

        $set('suggested_post_text', $result['post_text']);

        if (! $improve) {
            if (filled($result['cta_type'])) {
                $set('cta_type', $result['cta_type']);
            }
            if (filled($result['cta_url'])) {
                $set('cta_url', $result['cta_url']);
            }
            if (filled($result['language_code'])) {
                $set('language_code', $result['language_code']);
            }
        }

        Notification::make()
            ->title($improve ? __('Post text improved.') : __('Post text generated.'))
            ->body(__('Review and edit it before publishing.'))
            ->success()
            ->send();
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function runImageGeneration(Get $get, Set $set, ?LocationSeoSuggestion $record): void
    {
        // Saved posts use the durable asynchronous path: the UI only queues a
        // job and returns immediately (customer never waits on the provider
        // through Livewire/Cloudflare).
        if ($record !== null) {
            app(GooglePostImageGenerationService::class)->startForPost($record, (int) Filament::auth()->id());
            $set('generated_image_path', null);
            $set('post_image_url', null);
            $set('image_source_key', null);

            Notification::make()
                ->title(__('Image generation started.'))
                ->body(__('Generating image… this may take a couple of minutes. You can leave this page.'))
                ->info()
                ->send();

            return;
        }

        $lock = self::generationLock('google-post-image');
        if (! $lock->get()) {
            Notification::make()
                ->title(__('Generation already in progress.'))
                ->body(__('Please wait a moment and try again.'))
                ->warning()
                ->send();

            return;
        }

        $post = self::workingPost($record, $get);
        $post->suggested_post_text = $get('suggested_post_text');
        $post->post_image_url = $get('post_image_url');

        try {
            $verified = app(VerifiedGooglePostImageService::class)->prepare($post);
            if ($verified['status'] !== 'ready' || ! isset($verified['image'])) {
                throw new \RuntimeException((string) ($verified['reason'] ?? 'pixel_reality_rejected'));
            }
            $image = $verified['image'];
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__('Could not generate image.'))
                ->body(GooglePostImageGenerator::customerFacingReason($exception))
                ->danger()
                ->send();

            return;
        } finally {
            $lock->release();
        }

        $set('generated_image_path', $image['path']);
        $set('post_image_url', $image['url']);
        $set('post_image_alt', Str::limit((string) ($get('post_image_alt') ?: $post->title ?: 'Google post image'), 255));
        $set('image_source_key', 'ai_generated');
        $set('image_media_id', null);

        Notification::make()->title(__('Image generated.'))->body(__('Review it before publishing. You can regenerate, upload instead, or remove it.'))->success()->send();
    }

    /**
     * Prevent duplicate concurrent OpenAI generations from rapid double-clicks.
     * The lock auto-expires after 2 minutes even if a request dies mid-flight,
     * so a failed generation can always be retried.
     */
    private static function generationLock(string $operation): Lock
    {
        $tenantId = Filament::getTenant()?->getKey();
        $userId = Filament::auth()->id();

        return cache()->lock(
            'google-post-generation:'.$operation.':'.($tenantId ?? 'none').':'.($userId ?? 'none'),
            120,
        );
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function photoPreview(Get $get, ?LocationSeoSuggestion $record): HtmlString
    {
        $overlay = '';
        $fresh = $record !== null ? LocationSeoSuggestion::query()->find($record->id) : null;

        if ($fresh !== null) {
            $service = app(GooglePostImageGenerationService::class);
            $state = $service->uiStateFor($fresh);

            if (in_array($state, ['queued', 'generating'], true)) {
                $overlay = '<div wire:poll.3s="refreshGooglePostImageGeneration" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">'
                    .__('Generating image… this may take a couple of minutes. You can leave this page.').'</div>';
            } elseif ($state === 'failed') {
                $overlay = '<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-200">'
                    .__("We couldn't generate the image. Try again.").'</div>';
            } elseif (
                $state === 'ready'
                && blank($get('generated_image_path'))
                && filled($fresh->generated_image_path)
            ) {
                $overlay = '<div wire:poll.1s="refreshGooglePostImageGeneration" class="hidden"></div>';
            }
        }

        $url = self::selectedImageUrlFromGet($get, $record);
        if ($url === null && $fresh !== null && filled($fresh->post_image_url)) {
            $url = $fresh->post_image_url;
        }

        if ($url === null) {
            return new HtmlString($overlay.'<p class="text-sm text-gray-500 dark:text-gray-400">'.__('No photo selected yet.').'</p>');
        }

        $source = (string) ($get('image_source_key') ?? '');
        if ($source === '' && $record !== null) {
            $source = (string) data_get($record->metadata, 'manager.image.image_source', '');
        }
        $label = match ($source) {
            'customer_upload' => __('Your image'),
            'location_image' => __('Location image'),
            'business_image' => __('Business image'),
            'ai_generated' => __('AI generated'),
            default => __('Your image'),
        };

        return new HtmlString(
            $overlay.'<div class="space-y-2"><div class="flex justify-center"><img src="'.e($url).'" alt="'.e((string) ($get('post_image_alt') ?? '')).'" class="max-h-96 w-auto max-w-[860px] rounded-lg border border-gray-200 object-contain dark:border-gray-800" /></div>'
            .'<div class="text-center text-xs font-medium text-gray-500 dark:text-gray-400">'.e($label).'</div></div>'
        );
    }

    private static function requestedLocationId(): ?int
    {
        $contentIdeaId = request()->integer('content_idea_id');

        if ($contentIdeaId > 0) {
            return ContentIdea::query()->whereKey($contentIdeaId)->value('location_id');
        }

        $ideaId = request()->integer('idea_id');
        $suggestionId = request()->integer('suggestion_id');

        if ($ideaId > 0) {
            return LocationContentIdea::query()->whereKey($ideaId)->value('location_id');
        }

        if ($suggestionId > 0) {
            return LocationSeoSuggestion::query()->whereKey($suggestionId)->value('location_id');
        }

        return null;
    }

    private static function locationFor(int $locationId): ?Location
    {
        if ($locationId <= 0 || Filament::getTenant() === null) {
            return null;
        }

        return Location::query()
            ->whereKey($locationId)
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();
    }

    /**
     * Persist customer-safe image provenance metadata on save. Explicit
     * customer choices (upload/library/AI) are recorded so Content Manager
     * reruns never replace them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyImageSourceMetadata(array $data, ?LocationSeoSuggestion $record = null): array
    {
        $source = (string) ($data['image_source_key'] ?? '');
        $mediaId = (int) ($data['image_media_id'] ?? 0);
        $hasUploadedMedia = $record !== null && $record->getMedia('post_image')->isNotEmpty();

        if ($source === '' && $hasUploadedMedia && filled($data['post_image_url'] ?? null)) {
            $source = 'customer_upload';
        }

        unset($data['image_source_key'], $data['image_media_id'], $data['library_image_id']);

        if ($source === '') {
            return $data;
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $image = is_array($manager['image'] ?? null) ? $manager['image'] : [];
        $image['image_source'] = $source;
        if ($mediaId > 0) {
            $image['media_id'] = $mediaId;
        }
        $image['image_context_status'] = $image['image_context_status'] ?? 'CURRENT';
        $manager['image'] = $image;
        $metadata['manager'] = $manager;
        $data['metadata'] = $metadata;

        return $data;
    }

    private static function requestedSourceKind(): string
    {
        if (request()->integer('idea_id') > 0) {
            return 'idea_source';
        }

        if (request()->integer('suggestion_id') > 0) {
            $suggestion = LocationSeoSuggestion::query()->find(request()->integer('suggestion_id'));

            return $suggestion && in_array($suggestion->suggestion_type, ['local_event_content', 'event_post_draft', 'event'], true)
                ? 'local_event'
                : 'profile_opportunity';
        }

        return 'manual';
    }

    private static function requestedTitle(): ?string
    {
        /*
         * Step 29A — a Content Idea already decided the topic, so the composer
         * opens on that topic and the existing copy workflow drafts the text.
         */
        $contentIdeaId = request()->integer('content_idea_id');

        if ($contentIdeaId > 0) {
            return ContentIdea::query()->whereKey($contentIdeaId)->value('title');
        }

        $ideaId = request()->integer('idea_id');

        if ($ideaId <= 0) {
            return null;
        }

        $idea = LocationContentIdea::query()->find($ideaId);

        return $idea ? Str::limit($idea->content, 100) : null;
    }

    private static function requestedIdeaPhotoUrl(): ?string
    {
        $ideaId = request()->integer('idea_id');

        if ($ideaId <= 0) {
            return null;
        }

        $idea = LocationContentIdea::query()->find($ideaId);

        return $idea?->getFirstMediaUrl('idea_photos');
    }

    /**
     * @return array<int, string>
     */
    private static function ideaOptions(): array
    {
        return LocationContentIdea::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->orderByDesc('created_at')
            ->get()
            ->mapWithKeys(fn (LocationContentIdea $idea): array => [$idea->id => Str::limit((string) $idea->content, 70)])
            ->toArray();
    }

    /**
     * @return array<int, string>
     */
    private static function suggestionOptions(string $kind): array
    {
        $query = LocationSeoSuggestion::query()
            ->whereIn('suggestion_type', LocationSeoSuggestion::POST_TYPES)
            ->tap(fn (Builder $q): Builder => LocationScopedDashboardResource::scope($q));

        if ($kind === 'local_event') {
            $query->whereIn('suggestion_type', ['local_event_content', 'event_post_draft', 'event']);
        } else {
            $query->whereIn('suggestion_type', ['google_post', 'review_driven_content', 'seasonal_content', 'offer', 'product_service']);
        }

        return $query
            ->orderByDesc('generated_at')
            ->limit(100)
            ->get()
            ->mapWithKeys(fn (LocationSeoSuggestion $suggestion): array => [$suggestion->id => Str::limit((string) ($suggestion->title ?: $suggestion->suggested_post_text), 70)])
            ->toArray();
    }

    /**
     * @return array<int, string>
     */
    private static function sourcePhotoOptions(int $ideaId): array
    {
        if ($ideaId <= 0) {
            return [];
        }

        $idea = LocationContentIdea::query()->find($ideaId);

        if ($idea === null) {
            return [];
        }

        return $idea->getMedia('idea_photos')
            ->mapWithKeys(fn ($media, int $index): array => [$media->id => __('Photo :number', ['number' => $index + 1])])
            ->toArray();
    }

    private static function recordSourceDetail(LocationSeoSuggestion $record): ?string
    {
        if ($record->post_source === 'content_idea' && $record->post_source_record_id !== null) {
            $contentIdea = ContentIdea::query()
                ->where('tenant_id', $record->tenant_id)
                ->whereKey((int) $record->post_source_record_id)
                ->first();

            if ($contentIdea !== null) {
                return Str::limit((string) $contentIdea->why_now, 220);
            }
        }

        if ($record->post_source === 'idea_source' && $record->post_source_record_id !== null) {
            $idea = LocationContentIdea::query()->find($record->post_source_record_id);

            return $idea ? Str::limit((string) $idea->content, 220) : null;
        }

        if (in_array($record->post_source, ['profile_opportunity', 'local_event', 'seasonal', 'review_driven'], true)
            && $record->post_source_record_id !== null) {
            $suggestion = LocationSeoSuggestion::query()->find($record->post_source_record_id);

            return $suggestion
                ? Str::limit((string) ($suggestion->summary ?: $suggestion->reason ?: $suggestion->suggested_post_text), 220)
                : null;
        }

        if (filled($record->source_event_title)) {
            return Str::limit((string) $record->source_event_title, 220);
        }

        return filled($record->reason) ? Str::limit((string) $record->reason, 220) : null;
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function verifyWarning(Get $get): ?string
    {
        if (! in_array($get('source_kind'), ['profile_opportunity', 'local_event'], true) || $get('source_suggestion_id') === null) {
            return null;
        }

        $suggestion = LocationSeoSuggestion::query()->find((int) $get('source_suggestion_id'));

        if ($suggestion === null || $suggestion->status !== 'needs_verification') {
            return null;
        }

        return __('Verify the details below before publishing: :reason', [
            'reason' => (string) ($suggestion->metadata['verify_before_publishing'] ?? $suggestion->summary ?? 'Please confirm the facts are still accurate.'),
        ]);
    }

    private static function recordTimezone(LocationSeoSuggestion $record): string
    {
        return $record->location?->timezone ?: (string) config('app.timezone');
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function previewBusiness(Get $get): ?string
    {
        $locationId = (int) ($get('location_id') ?? 0);

        if ($locationId <= 0) {
            return null;
        }

        $location = Location::query()->find($locationId);

        if ($location === null) {
            return null;
        }

        return $location->name.($location->city ? ' — '.$location->city : '');
    }

    public static function ctaLabel(?string $type): ?string
    {
        return match ($type) {
            'BOOK' => __('Book'),
            'ORDER' => __('Order'),
            'SHOP' => __('Shop'),
            'LEARN_MORE' => __('Learn more'),
            'SIGN_UP' => __('Sign up'),
            'CALL' => __('Call'),
            default => null,
        };
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function previewEvent(Get $get): ?string
    {
        $title = (string) ($get('event_title') ?? '');
        $start = $get('event_start_date') ? Carbon::parse($get('event_start_date'))->toDateString() : null;
        $end = $get('event_end_date') ? Carbon::parse($get('event_end_date'))->toDateString() : null;

        return trim(implode(' — ', array_filter([$title, $start, $end])));
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function previewOffer(Get $get): ?string
    {
        $parts = array_filter([
            $get('offer_coupon_code') ? __('Coupon: :code', ['code' => $get('offer_coupon_code')]) : null,
            $get('offer_redeem_online_url') ? __('Redeem: :url', ['url' => $get('offer_redeem_online_url')]) : null,
            $get('offer_terms_conditions'),
        ]);

        return $parts === [] ? null : implode(' — ', $parts);
    }

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function previewCard(Get $get, ?LocationSeoSuggestion $record): HtmlString
    {
        $business = self::previewBusiness($get);
        $imageUrl = self::selectedImageUrlFromGet($get, $record);
        $text = (string) ($get('suggested_post_text') ?? '');
        $alt = (string) ($get('post_image_alt') ?? '');
        $postType = (string) ($get('post_type') ?? 'update');
        $ctaLabel = self::ctaLabel((string) ($get('cta_type') ?? ''));
        $ctaUrl = (string) ($get('cta_url') ?? '');

        $html = '<div class="mx-auto max-w-2xl">';
        $html .= '<div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">';
        $html .= '<div class="flex items-baseline justify-between gap-2 border-b border-gray-100 px-4 py-3 dark:border-gray-800">';
        $html .= '<span class="truncate text-sm font-semibold text-gray-900 dark:text-white">'.e($business ?: __('Select a location')).'</span>';
        $html .= '<span class="shrink-0 text-xs text-gray-400">'.__('Google post').'</span>';
        $html .= '</div>';

        if ($imageUrl !== null) {
            $html .= '<img src="'.e($imageUrl).'" alt="'.e($alt).'" class="aspect-video w-full object-cover" />';
        } else {
            $html .= '<div class="flex aspect-video w-full items-center justify-center bg-gray-100 dark:bg-gray-800">';
            $html .= '<span class="text-xs text-gray-400">'.__('No photo selected yet.').'</span>';
            $html .= '</div>';
        }

        $html .= '<div class="space-y-3 p-4">';
        $html .= '<p class="whitespace-pre-wrap text-sm leading-relaxed text-gray-800 dark:text-gray-200">'.e($text ?: __('No post text yet.')).'</p>';

        if ($ctaLabel !== null) {
            $html .= '<div>';
            $html .= '<span class="inline-flex items-center rounded-md border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 dark:border-gray-600 dark:text-gray-200">'.e($ctaLabel).'</span>';
            if (filled($ctaUrl)) {
                $html .= '<div class="mt-1 max-w-full truncate text-xs text-gray-400">'.e($ctaUrl).'</div>';
            }
            $html .= '</div>';
        }

        if ($postType === 'event') {
            $eventLine = self::previewEvent($get);
            if ($eventLine !== null) {
                $html .= '<p class="text-xs text-gray-500 dark:text-gray-400">'.e($eventLine).'</p>';
            }
        } elseif ($postType === 'offer') {
            $offerLine = self::previewOffer($get);
            if ($offerLine !== null) {
                $html .= '<p class="text-xs text-gray-500 dark:text-gray-400">'.e($offerLine).'</p>';
            }
        }

        $html .= '<p class="border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800">'.__('Approximate preview — Google renders posts in its own format.').'</p>';
        $html .= '</div></div></div>';

        return new HtmlString($html);
    }

    /**
     * Rich confirmation modal content for the Publish to Google action.
     *
     * @param  array<string, mixed>  $data
     */
    public static function publishConfirmationHtml(array $data, ?LocationSeoSuggestion $record): string
    {
        $locationName = self::confirmationLocationName($data, $record);
        $imageUrl = self::selectedImageUrlFromData($data, $record);
        $text = (string) ($data['suggested_post_text'] ?? '');
        $postType = (string) ($data['post_type'] ?? 'update');
        $ctaLabel = self::ctaLabel((string) ($data['cta_type'] ?? ''));
        $ctaUrl = (string) ($data['cta_url'] ?? '');

        $html = '<div class="space-y-4">';
        $html .= '<p class="text-sm text-gray-600 dark:text-gray-300">';
        $html .= e(__('This will publish this post to the connected Google Business Profile for :location.', [
            'location' => $locationName ?: __('this location'),
        ]));
        $html .= '</p>';

        if ($imageUrl !== null) {
            $html .= '<img src="'.e($imageUrl).'" alt="" class="max-h-52 w-full rounded-lg border border-gray-200 object-cover dark:border-gray-800" />';
        }

        $html .= '<div class="rounded-lg border border-gray-200 p-3 dark:border-gray-800">';
        $html .= '<p class="whitespace-pre-wrap text-sm text-gray-800 dark:text-gray-200">'.e($text ?: __('No post text yet.')).'</p>';

        if ($ctaLabel !== null) {
            $html .= '<div class="mt-2">';
            $html .= '<span class="inline-flex items-center rounded-md border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 dark:border-gray-600 dark:text-gray-200">'.e($ctaLabel).'</span>';
            if (filled($ctaUrl)) {
                $html .= '<div class="mt-1 truncate text-xs text-gray-400">'.e($ctaUrl).'</div>';
            }
            $html .= '</div>';
        }

        if ($postType === 'event' && filled($data['event_title'] ?? null)) {
            $html .= '<p class="mt-2 text-xs text-gray-500 dark:text-gray-400">'.e(__('Event: :title', ['title' => $data['event_title']])).'</p>';
        } elseif ($postType === 'offer' && filled($data['offer_coupon_code'] ?? null)) {
            $html .= '<p class="mt-2 text-xs text-gray-500 dark:text-gray-400">'.e(__('Offer coupon: :code', ['code' => $data['offer_coupon_code']])).'</p>';
        }

        $html .= '</div></div>';

        return $html;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function confirmationLocationName(array $data, ?LocationSeoSuggestion $record): ?string
    {
        $locationId = (int) ($data['location_id'] ?? ($record?->location_id ?? 0));

        if ($locationId <= 0) {
            return $record?->location?->name;
        }

        return Location::query()->whereKey($locationId)->value('name');
    }

    private static function workingPost(?LocationSeoSuggestion $record, Get $get): LocationSeoSuggestion
    {
        $post = $record ?? new LocationSeoSuggestion;

        $post->tenant_id = Filament::getTenant()?->id;
        $post->location_id = (int) ($get('location_id') ?? $post->location_id);
        $post->title = $get('title') ?? $post->title;
        $post->suggestion_type = 'google_post';
        $post->post_type = $get('post_type') ?? $post->post_type;

        if ($post->post_source === null) {
            $kind = (string) ($get('source_kind') ?? 'manual');

            if ($kind === 'idea_source' && filled($get('source_idea_id'))) {
                $post->post_source = 'idea_source';
                $post->post_source_record_id = (int) $get('source_idea_id');
            } elseif (in_array($kind, ['profile_opportunity', 'local_event'], true) && filled($get('source_suggestion_id'))) {
                $post->post_source = $kind;
                $post->post_source_record_id = (int) $get('source_suggestion_id');

                $source = LocationSeoSuggestion::query()->find((int) $get('source_suggestion_id'));
                if ($source !== null) {
                    $post->source_event_title = $source->source_event_title;
                    $post->source_event_date = $source->source_event_date;
                    $post->source_domain = $source->source_domain;
                    $post->reason = $source->reason;
                    $post->evidence = $source->evidence;
                }
            } else {
                $post->post_source = 'manual';
            }
        }

        $post->language_code = $get('language_code') ?? $post->language_code;

        return $post;
    }

    private static function primaryActionLabel(LocationSeoSuggestion $record): string
    {
        return match ($record->publish_status) {
            BundleGooglePostPublisher::STATUS_READY => __('Review & publish'),
            BundleGooglePostPublisher::STATUS_DRAFT, null => __('Edit'),
            BundleGooglePostPublisher::STATUS_SCHEDULED => __('View'),
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE => __('View status'),
            BundleGooglePostPublisher::STATUS_PUBLISHED => __('View'),
            BundleGooglePostPublisher::STATUS_REJECTED,
            BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
            BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE => __('Review issue'),
            BundleGooglePostPublisher::STATUS_ARCHIVED => __('View'),
            default => __('Review / edit'),
        };
    }
}
