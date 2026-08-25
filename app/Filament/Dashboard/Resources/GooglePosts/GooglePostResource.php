<?php

namespace App\Filament\Dashboard\Resources\GooglePosts;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\TenantPermissionService;
use BackedEnum;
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
            Select::make('location_id')
                ->label(__('Location'))
                ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                ->required()
                ->live()
                ->columnSpanFull(),
            Placeholder::make('source_info')
                ->label(__('Source / why this post'))
                ->content(fn (?LocationSeoSuggestion $record): ?string => $record?->customerSourceLabel() ?: self::requestedSourceLabel())
                ->columnSpanFull(),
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
                                    $result = app(\App\Services\Greplio\GooglePostTextGenerator::class)->generate($post);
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
                                    $result = app(\App\Services\Greplio\GooglePostTextGenerator::class)->generate($post);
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
                        ->maxSize(10240)
                        ->helperText(__('JPEG, PNG, or WebP. Replace or remove at any time before publishing.'))
                        ->columnSpanFull(),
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
                                    $image = app(\App\Services\Greplio\GooglePostImageGenerator::class)->generate($post);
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
                        ->placeholder(__('No CTA')),
                    TextInput::make('cta_url')
                        ->label(__('CTA URL'))
                        ->url()
                        ->visible(fn (Get $get): bool => filled($get('cta_type'))),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make(__('Event details'))
                ->schema([
                    TextInput::make('event_title')->label(__('Event title'))->maxLength(140),
                    DateTimePicker::make('event_start_date')->label(__('Event start')),
                    DateTimePicker::make('event_end_date')->label(__('Event end')),
                ])
                ->columns(3)
                ->visible(fn (Get $get): bool => $get('post_type') === 'event')
                ->columnSpanFull(),
            Section::make(__('Offer details'))
                ->schema([
                    TextInput::make('offer_coupon_code')->label(__('Coupon code'))->maxLength(120),
                    TextInput::make('offer_redeem_online_url')->label(__('Redeem online URL'))->url(),
                    Textarea::make('offer_terms_conditions')->label(__('Terms & conditions'))->rows(2)->maxLength(500),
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
                        ->visible(fn (Get $get): bool => $get('publish_mode') === 'schedule')
                        ->required(fn (Get $get): bool => $get('publish_mode') === 'schedule'),
                    Checkbox::make('confirmation')
                        ->label(__('I confirm this post is accurate and approved for public marketing.'))
                        ->dehydrated(false)
                        ->required(fn (string $operation): bool => $operation === 'create'),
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
                            return $record->published_at?->toDayDateTimeString();
                        }

                        if ($record->scheduled_for !== null) {
                            return $record->scheduled_for->toDayDateTimeString();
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
                    ->label(fn (LocationSeoSuggestion $record): string => $record->publish_status === BundleGooglePostPublisher::STATUS_READY ? __('Review & publish') : __('Review / edit'))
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
                            Notification::make()->title(__('Could not publish post.'))->body($exception->getMessage())->danger()->send();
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
                            ->required(),
                    ])
                    ->action(function (LocationSeoSuggestion $record, array $data, BundleGooglePostPublisher $publisher): void {
                        $record->update(['scheduled_for' => $data['scheduled_for']]);

                        try {
                            $publisher->publish($record->refresh(), 'schedule');
                            Notification::make()->title(__('Post scheduled for Google.'))->success()->send();
                        } catch (\Throwable $exception) {
                            Notification::make()->title(__('Could not schedule post.'))->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('checkStatus')
                    ->label(__('Check status'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->provider_post_id))
                    ->action(function (LocationSeoSuggestion $record, BundleGooglePostPublisher $publisher): void {
                        $post = $publisher->reconcile($record);
                        Notification::make()->title(__('Status updated.'))->body(self::customerStatusLabel($post->publish_status))->success()->send();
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
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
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
            return \Illuminate\Support\Facades\Storage::disk('public')->url((string) $record->generated_image_path);
        }

        if (filled($record->post_image_url)) {
            return $record->post_image_url;
        }

        if (filled($record->post_image_path)) {
            return \Illuminate\Support\Facades\Storage::disk('public')->url((string) $record->post_image_path);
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
            return \Illuminate\Support\Facades\Storage::disk('public')->url((string) $mediaPath);
        }

        return filled($get('post_image_url')) ? (string) $get('post_image_url') : null;
    }

    private static function requestedSourceLabel(): ?string
    {
        $ideaId = request()->integer('idea_id');
        $suggestionId = request()->integer('suggestion_id');

        if ($ideaId > 0) {
            return __('Source: Your idea');
        }

        if ($suggestionId > 0) {
            return __('Source: Greplio opportunity');
        }

        return __('Source: Manual post');
    }

    private static function requestedTitle(): ?string
    {
        $ideaId = request()->integer('idea_id');

        if ($ideaId <= 0) {
            return null;
        }

        $idea = \App\Models\LocationContentIdea::query()->find($ideaId);

        return $idea ? Str::limit($idea->content, 100) : null;
    }

    private static function requestedIdeaPhotoUrl(): ?string
    {
        $ideaId = request()->integer('idea_id');

        if ($ideaId <= 0) {
            return null;
        }

        $idea = \App\Models\LocationContentIdea::query()->find($ideaId);

        return $idea?->getFirstMediaUrl('idea_photos');
    }

    private static function workingPost(?LocationSeoSuggestion $record, Get $get): LocationSeoSuggestion
    {
        $post = $record ?? new LocationSeoSuggestion();

        $post->tenant_id = Filament::getTenant()?->id;
        $post->location_id = (int) ($get('location_id') ?? $post->location_id);
        $post->title = $get('title') ?? $post->title;
        $post->suggestion_type = 'google_post';
        $post->post_type = $get('post_type') ?? $post->post_type;

        if ($post->post_source === null) {
            $ideaId = request()->integer('idea_id');
            $suggestionId = request()->integer('suggestion_id');

            if ($ideaId > 0) {
                $post->post_source = 'idea_source';
                $post->post_source_record_id = $ideaId;
            } elseif ($suggestionId > 0) {
                $post->post_source = 'profile_opportunity';
                $post->post_source_record_id = $suggestionId;
            }
        }

        $post->source_event_title = $post->source_event_title;
        $post->source_event_date = $post->source_event_date;
        $post->source_domain = $post->source_domain;
        $post->language_code = $get('language_code') ?? $post->language_code;

        return $post;
    }
}
