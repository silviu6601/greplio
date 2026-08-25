<?php

namespace App\Filament\Dashboard\Resources\GooglePosts;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\TenantPermissionService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class GooglePostResource extends Resource
{
    protected static ?string $model = LocationSeoSuggestion::class;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 21;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Location'))
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->required()
                        ->live()
                        ->default(fn (): ?int => self::requestedLocationId())
                        ->helperText(fn (Get $get): ?string => filled($get('location_id'))
                            ? __('Posts use local time from :timezone.', ['timezone' => self::locationTimezone((int) $get('location_id'))])
                            : null)
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Source'))
                ->visible(fn (?LocationSeoSuggestion $record): bool => $record === null)
                ->schema([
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
                        ->dehydrated(false),
                    Select::make('source_idea_id')
                        ->label(__('Idea'))
                        ->options(fn (): array => self::ideaOptions())
                        ->searchable()
                        ->live()
                        ->dehydrated(false)
                        ->default(fn (): ?int => request()->integer('idea_id') ?: null)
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
                        })
                        ->visible(fn (Get $get): bool => $get('source_kind') === 'idea_source'),
                    Select::make('source_suggestion_id')
                        ->label(__('Suggestion'))
                        ->options(fn (Get $get): array => self::suggestionOptions((string) $get('source_kind')))
                        ->searchable()
                        ->live()
                        ->dehydrated(false)
                        ->default(fn (): ?int => request()->integer('suggestion_id') ?: null)
                        ->afterStateUpdated(function (Set $set, Get $get, ?int $state): void {
                            $source = $state > 0 ? LocationSeoSuggestion::query()->find($state) : null;
                            if ($source === null) {
                                return;
                            }
                            $set('location_id', $source->location_id);
                            if (blank($get('title'))) {
                                $set('title', (string) $source->title);
                            }
                            if (blank($get('suggested_post_text')) && filled($source->suggested_post_text)) {
                                $set('suggested_post_text', $source->suggested_post_text);
                            }
                        })
                        ->visible(fn (Get $get): bool => in_array($get('source_kind'), ['profile_opportunity', 'local_event'], true)),
                    Placeholder::make('source_detail')
                        ->label(__('Source detail'))
                        ->content(fn (Get $get): ?string => self::sourceDetail($get))
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => filled(self::sourceDetail($get))),
                    Placeholder::make('verify_warning')
                        ->label(__('Needs verification'))
                        ->content(fn (Get $get): ?string => self::verifyWarning($get))
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => filled(self::verifyWarning($get))),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Placeholder::make('record_source_info')
                ->label(__('Source / why this post'))
                ->content(function (?LocationSeoSuggestion $record): ?string {
                    if ($record === null) {
                        return null;
                    }

                    $label = $record->customerSourceLabel();
                    $detail = self::recordSourceDetail($record);

                    return $detail === null ? $label : $label.' — '.$detail;
                })
                ->columnSpanFull()
                ->visible(fn (?LocationSeoSuggestion $record): bool => $record !== null),
            Section::make(__('Post content'))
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
                    TextInput::make('title')
                        ->label(__('Post title'))
                        ->maxLength(120)
                        ->default(fn (): ?string => self::requestedTitle()),
                    Textarea::make('suggested_post_text')
                        ->label(__('Post copy'))
                        ->rows(6)
                        ->maxLength(1500)
                        ->helperText(__('You can edit this text at any time. Greplio never publishes automatically.')),
                    Actions::make([
                        Action::make('generateText')
                            ->label(__('Generate with AI'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                $post = self::workingPost($record, $get);

                                try {
                                    $result = app(GooglePostTextGenerator::class)->generate($post);
                                } catch (\Throwable $exception) {
                                    Notification::make()->title(__('Could not generate text.'))->body($exception->getMessage())->danger()->send();

                                    return;
                                }

                                $set('suggested_post_text', $result['post_text']);
                                if (filled($result['cta_type'])) {
                                    $set('cta_type', $result['cta_type']);
                                }
                                if (filled($result['cta_url'])) {
                                    $set('cta_url', $result['cta_url']);
                                }
                                if (filled($result['language_code'])) {
                                    $set('language_code', $result['language_code']);
                                }

                                Notification::make()->title(__('Post text generated.'))->body(__('Review and edit it before publishing.'))->success()->send();
                            }),
                        Action::make('improveText')
                            ->label(__('Improve'))
                            ->icon('heroicon-o-pencil-square')
                            ->color('gray')
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                $post = self::workingPost($record, $get);
                                $post->suggested_post_text = $get('suggested_post_text');

                                try {
                                    $result = app(GooglePostTextGenerator::class)->generate($post);
                                } catch (\Throwable $exception) {
                                    Notification::make()->title(__('Could not improve text.'))->body($exception->getMessage())->danger()->send();

                                    return;
                                }

                                $set('suggested_post_text', $result['post_text']);
                                Notification::make()->title(__('Post text improved.'))->success()->send();
                            }),
                    ]),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make(__('Image'))
                ->schema([
                    SpatieMediaLibraryFileUpload::make('post_image')
                        ->label(__('Upload image'))
                        ->collection('post_image')
                        ->image()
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
                        ->helperText(__('JPEG, PNG, or WebP up to 5 MB, at least 250 × 250 pixels. Replace or remove at any time before publishing.'))
                        ->columnSpanFull(),
                    Select::make('source_photo_id')
                        ->label(__('Choose source photo'))
                        ->placeholder(__('Use your uploaded idea photo'))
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
                        }),
                    TextInput::make('post_image_url')
                        ->label(__('Image URL'))
                        ->url()
                        ->helperText(__('Used for stable Greplio-hosted images, such as photos attached to an idea.'))
                        ->default(fn (): ?string => self::requestedIdeaPhotoUrl())
                        ->columnSpanFull(),
                    TextInput::make('post_image_alt')
                        ->label(__('Image alt text'))
                        ->maxLength(255)
                        ->columnSpanFull(),
                    TextInput::make('generated_image_path')
                        ->hidden(),
                    Placeholder::make('image_preview')
                        ->label(__('Preview'))
                        ->content(function (Get $get): ?HtmlString {
                            $url = self::imagePreviewUrl($get);

                            return $url
                                ? new HtmlString('<img src="'.e($url).'" alt="'.e((string) ($get('post_image_alt') ?? '')).'" class="max-h-64 rounded-lg border border-gray-200 dark:border-gray-800" />')
                                : new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400">'.__('No image selected yet.').'</p>');
                        })
                        ->columnSpanFull(),
                    Actions::make([
                        Action::make('generateImage')
                            ->label(__('Generate image with AI'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->action(function (Get $get, Set $set, ?LocationSeoSuggestion $record): void {
                                $post = self::workingPost($record, $get);
                                $post->suggested_post_text = $get('suggested_post_text');
                                $post->post_image_url = $get('post_image_url');

                                try {
                                    $image = app(GooglePostImageGenerator::class)->generate($post);
                                } catch (\Throwable $exception) {
                                    Notification::make()->title(__('Could not generate image.'))->body($exception->getMessage())->danger()->send();

                                    return;
                                }

                                $set('generated_image_path', $image['path']);
                                $set('post_image_url', $image['url']);
                                $set('post_image_alt', Str::limit((string) ($get('post_image_alt') ?: $post->title ?: 'Google post image'), 255));

                                Notification::make()->title(__('Image generated.'))->body(__('Review it before publishing. You can regenerate, upload instead, or remove it.'))->success()->send();
                            }),
                    ]),
                ])
                ->columnSpanFull(),
            Section::make(__('Call to action'))
                ->schema([
                    Select::make('cta_type')
                        ->label(__('CTA type'))
                        ->options([
                            'BOOK' => __('Book'),
                            'ORDER' => __('Order'),
                            'SHOP' => __('Shop'),
                            'LEARN_MORE' => __('Learn more'),
                            'SIGN_UP' => __('Sign up'),
                            'CALL' => __('Call'),
                        ])
                        ->placeholder(__('No CTA'))
                        ->live(),
                    TextInput::make('cta_url')
                        ->label(__('CTA URL'))
                        ->url()
                        ->required(fn (Get $get): bool => filled($get('cta_type')))
                        ->visible(fn (Get $get): bool => filled($get('cta_type')))
                        ->helperText(__('Google shows this button only with a valid URL.')),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make(__('Event details'))
                ->schema([
                    TextInput::make('event_title')->label(__('Event title'))->maxLength(58)->helperText(__('Google allows up to 58 characters.')),
                    DateTimePicker::make('event_start_date')->label(__('Event start')),
                    DateTimePicker::make('event_end_date')->label(__('Event end')),
                ])
                ->columns(3)
                ->visible(fn (Get $get): bool => $get('post_type') === 'event')
                ->columnSpanFull(),
            Section::make(__('Offer details'))
                ->schema([
                    TextInput::make('offer_coupon_code')->label(__('Coupon code'))->maxLength(58)->helperText(__('Google allows up to 58 characters.')),
                    TextInput::make('offer_redeem_online_url')->label(__('Redeem online URL'))->url(),
                    Textarea::make('offer_terms_conditions')->label(__('Terms & conditions'))->rows(2)->maxLength(1500),
                ])
                ->columns(2)
                ->visible(fn (Get $get): bool => $get('post_type') === 'offer')
                ->columnSpanFull(),
            Select::make('language_code')
                ->label(__('Language'))
                ->options([
                    'en' => 'English',
                    'ro' => 'Română',
                    'de' => 'Deutsch',
                    'fr' => 'Français',
                    'it' => 'Italiano',
                    'es' => 'Español',
                ]),
            Section::make(__('Publishing'))
                ->schema([
                    Select::make('publish_mode')
                        ->label(__('Publishing'))
                        ->options([
                            'publish_now' => __('Publish now'),
                            'schedule' => __('Schedule'),
                        ])
                        ->default('publish_now')
                        ->live()
                        ->dehydrated(false)
                        ->required(),
                    DateTimePicker::make('scheduled_for')
                        ->label(__('Schedule for'))
                        ->seconds(false)
                        ->helperText(fn (Get $get): ?string => filled($get('location_id'))
                            ? __('Times are in :timezone, the location local time.', ['timezone' => self::locationTimezone((int) $get('location_id'))])
                            : null)
                        ->visible(fn (Get $get): bool => $get('publish_mode') === 'schedule')
                        ->required(fn (Get $get): bool => $get('publish_mode') === 'schedule'),
                    Checkbox::make('confirmation')
                        ->label(__('I confirm this post is accurate and approved for public marketing.'))
                        ->dehydrated(false)
                        ->required(fn (string $operation): bool => $operation === 'create'),
                ])
                ->columnSpanFull(),
            Section::make(__('Preview'))
                ->schema([
                    Placeholder::make('preview_business')
                        ->label(__('Business'))
                        ->content(fn (Get $get): ?string => self::previewBusiness($get)),
                    Placeholder::make('preview_image')
                        ->label(__('Image'))
                        ->content(function (Get $get): ?HtmlString {
                            $url = self::imagePreviewUrl($get);

                            return $url
                                ? new HtmlString('<img src="'.e($url).'" alt="'.e((string) ($get('post_image_alt') ?? '')).'" class="max-h-64 rounded-lg border border-gray-200 dark:border-gray-800" />')
                                : new HtmlString('<p class="text-sm text-gray-500 dark:text-gray-400">'.__('No image selected yet.').'</p>');
                        }),
                    Placeholder::make('preview_text')
                        ->label(__('Post text'))
                        ->content(fn (Get $get): HtmlString => new HtmlString('<p class="whitespace-pre-wrap text-sm">'.e((string) ($get('suggested_post_text') ?: __('No copy yet.'))).'</p>')),
                    Placeholder::make('preview_cta')
                        ->label(__('Call to action'))
                        ->content(fn (Get $get): ?string => self::previewCta($get))
                        ->visible(fn (Get $get): bool => filled($get('cta_type'))),
                    Placeholder::make('preview_event')
                        ->label(__('Event'))
                        ->content(fn (Get $get): ?string => self::previewEvent($get))
                        ->visible(fn (Get $get): bool => $get('post_type') === 'event'),
                    Placeholder::make('preview_offer')
                        ->label(__('Offer'))
                        ->content(fn (Get $get): ?string => self::previewOffer($get))
                        ->visible(fn (Get $get): bool => $get('post_type') === 'offer'),
                    Placeholder::make('preview_timing')
                        ->label(__('Publishing'))
                        ->content(fn (Get $get): ?string => self::previewTiming($get)),
                    Placeholder::make('preview_note')
                        ->label(__('Note'))
                        ->content(__('This is an approximate preview. Google renders posts in its own format, and Greplio only marks a post Published after Google confirms it.'))
                        ->columnSpanFull(),
                ])
                ->columns(2)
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
                Action::make('publishNow')
                    ->label(__('Publish to Google'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (LocationSeoSuggestion $record): bool => self::canPublish($record))
                    ->action(function (LocationSeoSuggestion $record, BundleGooglePostPublisher $publisher): void {
                        try {
                            $publisher->publish($record, 'now');
                            Notification::make()->title(__('Post submitted to Google publishing.'))->success()->send();
                        } catch (\Throwable $exception) {
                            Notification::make()->title(__('Could not publish post.'))->body(BundleGooglePostPublisher::customerFacingReason($exception))->danger()->send();
                        }
                    }),
                Action::make('schedulePost')
                    ->label(__('Schedule post'))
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
            ->emptyStateHeading(__('No Google posts yet'))
            ->emptyStateDescription(__('Create a post from an idea, an opportunity, or from scratch. Greplio never posts automatically.'));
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
        return __('Google Posts');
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
     * @param  Get<string, mixed>  $get
     */
    private static function imagePreviewUrl(Get $get): ?string
    {
        $mediaPath = $get('generated_image_path');
        if (filled($mediaPath)) {
            return Storage::disk('public')->url((string) $mediaPath);
        }

        return filled($get('post_image_url')) ? (string) $get('post_image_url') : null;
    }

    private static function requestedLocationId(): ?int
    {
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

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function sourceDetail(Get $get): ?string
    {
        if ($get('source_kind') === 'idea_source' && $get('source_idea_id') !== null) {
            $idea = LocationContentIdea::query()->find((int) $get('source_idea_id'));

            return $idea ? __('Your idea: :content', ['content' => Str::limit((string) $idea->content, 220)]) : null;
        }

        if (in_array($get('source_kind'), ['profile_opportunity', 'local_event'], true) && $get('source_suggestion_id') !== null) {
            $suggestion = LocationSeoSuggestion::query()->find((int) $get('source_suggestion_id'));

            if ($suggestion === null) {
                return null;
            }

            $detail = (string) ($suggestion->summary ?: $suggestion->reason ?: $suggestion->suggested_post_text);

            return __('Greplio recommendation: :content', ['content' => Str::limit($detail, 220)]);
        }

        return null;
    }

    private static function recordSourceDetail(LocationSeoSuggestion $record): ?string
    {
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

    private static function locationTimezone(int $locationId): string
    {
        $timezone = Location::query()->whereKey($locationId)->value('timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : (string) config('app.timezone');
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

    /**
     * @param  Get<string, mixed>  $get
     */
    private static function previewCta(Get $get): ?string
    {
        $label = (string) ($get('cta_type') ?? '');
        $url = (string) ($get('cta_url') ?? '');

        return trim($label.' '.$url);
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
    private static function previewTiming(Get $get): ?string
    {
        if ($get('publish_mode') === 'schedule' && filled($get('scheduled_for'))) {
            $timezone = self::locationTimezone((int) ($get('location_id') ?? 0));

            return __('Scheduled: :date (:timezone)', [
                'date' => Carbon::parse($get('scheduled_for'), $timezone)->toDayDateTimeString(),
                'timezone' => $timezone,
            ]);
        }

        return __('Publish now');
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
