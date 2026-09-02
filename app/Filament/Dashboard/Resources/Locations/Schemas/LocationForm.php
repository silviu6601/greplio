<?php

namespace App\Filament\Dashboard\Resources\Locations\Schemas;

use App\Constants\GreplioVisual;
use App\Constants\LocationStatus;
use App\Models\Location;
use App\Services\Greplio\Reporting\LocationScorecardService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

class LocationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Location scorecard'))
                    ->description(__('Based on current tenant data.'))
                    ->visible(fn (?Location $record): bool => self::scorecard($record) !== null)
                    ->schema([
                        Grid::make(4)
                            ->schema([
                                Placeholder::make('scorecard_score')
                                    ->label(__('Score'))
                                    ->content(fn (?Location $record): string => (string) (self::scorecard($record)['score'] ?? 0)),
                                Placeholder::make('scorecard_health_label')
                                    ->label(__('Health'))
                                    ->content(fn (?Location $record): string => (string) (self::scorecard($record)['health_label'] ?? __('Watch'))),
                                Placeholder::make('scorecard_average_rating')
                                    ->label(__('Average rating'))
                                    ->content(fn (?Location $record): string => number_format((float) (self::metrics($record)['average_rating'] ?? 0), 2)),
                                Placeholder::make('scorecard_review_count')
                                    ->label(__('Reviews'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['review_count'] ?? 0)),
                                Placeholder::make('scorecard_new_reviews_30d')
                                    ->label(__('New reviews 30d'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['new_reviews_30d'] ?? 0)),
                                Placeholder::make('scorecard_low_rating_reviews_30d')
                                    ->label(__('Low ratings 30d'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['low_rating_reviews_30d'] ?? 0)),
                                Placeholder::make('scorecard_unanswered_reviews')
                                    ->label(__('Unanswered reviews'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['unanswered_reviews'] ?? 0)),
                                Placeholder::make('scorecard_risky_reviews_open')
                                    ->label(__('Open risk alerts'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['risky_reviews_open'] ?? 0)),
                                Placeholder::make('scorecard_reply_drafts_pending_approval')
                                    ->label(__('Pending reply drafts'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['reply_drafts_pending_approval'] ?? 0)),
                                Placeholder::make('scorecard_open_tasks')
                                    ->label(__('Open tasks'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['open_tasks'] ?? 0)),
                                Placeholder::make('scorecard_overdue_tasks')
                                    ->label(__('Overdue tasks'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['overdue_tasks'] ?? 0)),
                                Placeholder::make('scorecard_escalated_tasks')
                                    ->label(__('Escalated tasks'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['escalated_tasks'] ?? 0)),
                                Placeholder::make('scorecard_notification_failures_30d')
                                    ->label(__('Notification failures 30d'))
                                    ->content(fn (?Location $record): string => (string) (self::metrics($record)['notification_delivery_failures_30d'] ?? 0)),
                                Placeholder::make('scorecard_profile_sync')
                                    ->label(__('Google monitoring'))
                                    ->content(fn (?Location $record): string => self::profileSyncText($record)),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Location Details'))
                    ->description(__('Manual setup is an advanced fallback. Usually, start by finding the location on Google so Greplio can fill these details for you.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('Name'))
                                    ->helperText(__('Use the public business or location name customers recognize.'))
                                    ->placeholder(__('Example: Greplio Dental Downtown'))
                                    ->required()
                                    ->maxLength(255)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Set $set, ?string $state) => $set('slug', Str::slug($state ?? ''))),
                                TextInput::make('slug')
                                    ->label(__('Slug'))
                                    ->helperText(__('A simple internal URL name. Greplio fills this from the location name.'))
                                    ->placeholder(__('greplio-dental-downtown'))
                                    ->required()
                                    ->maxLength(255)
                                    ->rules(['alpha_dash'])
                                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule) {
                                        return $rule->where('tenant_id', Filament::getTenant()->id);
                                    }),
                                Select::make('status')
                                    ->label(__('Status'))
                                    ->helperText(__('Active locations count toward your plan limit and are monitored.'))
                                    ->options([
                                        LocationStatus::ACTIVE => __('Active'),
                                        LocationStatus::INACTIVE => __('Inactive'),
                                        LocationStatus::ARCHIVED => __('Archived'),
                                    ])
                                    ->default(LocationStatus::ACTIVE)
                                    ->required(),
                                TextInput::make('region')
                                    ->label(__('Region'))
                                    ->helperText(__('Optional. Use this for areas like Northeast, Bucharest, or Downtown.'))
                                    ->maxLength(255),
                                TextInput::make('phone')
                                    ->label(__('Phone'))
                                    ->placeholder(__('+12055550199'))
                                    ->tel()
                                    ->maxLength(255),
                                TextInput::make('website_url')
                                    ->label(__('Website URL'))
                                    ->helperText(__('Optional. Helps reports and profile checks point to the right business site.'))
                                    ->placeholder(__('https://yourbusiness.com'))
                                    ->url()
                                    ->maxLength(255),
                                TextInput::make('timezone')
                                    ->label(__('Timezone'))
                                    ->maxLength(255),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Address'))
                    ->description(__('Add enough address details to match this location with its public profile.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('address_line_1')
                                    ->label(__('Address Line 1'))
                                    ->maxLength(255),
                                TextInput::make('address_line_2')
                                    ->label(__('Address Line 2'))
                                    ->maxLength(255),
                                TextInput::make('formatted_address')
                                    ->label(__('Formatted Address'))
                                    ->helperText(__('Paste the full address if you have it. Greplio can use this to match profile data.'))
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                TextInput::make('city')
                                    ->label(__('City'))
                                    ->maxLength(255),
                                TextInput::make('state')
                                    ->label(__('State'))
                                    ->maxLength(255),
                                TextInput::make('postal_code')
                                    ->label(__('Postal Code'))
                                    ->maxLength(255),
                                TextInput::make('country')
                                    ->label(__('Country'))
                                    ->maxLength(2),
                                TextInput::make('latitude')
                                    ->label(__('Latitude'))
                                    ->numeric(),
                                TextInput::make('longitude')
                                    ->label(__('Longitude'))
                                    ->numeric(),
                                TextInput::make('google_maps_url')
                                    ->label(__('Google Maps URL'))
                                    ->helperText(__('Optional. Paste the Google Maps listing link to make review/profile matching easier.'))
                                    ->placeholder(__('https://maps.google.com/...'))
                                    ->url()
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Visuals & location images'))
                    ->description(__('Optional: choose subtle location mood for AI images and upload real images you approve for posts. Greplio never uses AI to invent real premises, staff, products or results.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('visual_use_business_profile')
                                    ->label(__('Use business visual style'))
                                    ->helperText(__('Off lets this location set its own subtle visual mood.')),
                                Select::make('visual_mood')
                                    ->label(__('Location mood'))
                                    ->options([
                                        'urban' => __('Urban'),
                                        'suburban' => __('Suburban'),
                                        'coastal' => __('Coastal'),
                                        'mountain' => __('Mountain'),
                                        'warm climate' => __('Warm climate'),
                                        'winter' => __('Winter'),
                                        'modern downtown' => __('Modern downtown'),
                                        'family neighborhood' => __('Family neighborhood'),
                                        'regional seasonal' => __('Regional seasonal'),
                                    ]),
                                Select::make('visual_environment')
                                    ->label(__('Environment feel'))
                                    ->options([
                                        'indoor' => __('Indoor'),
                                        'outdoor' => __('Outdoor'),
                                        'mixed' => __('Mixed'),
                                    ]),
                            ]),
                        Textarea::make('visual_notes')
                            ->label(__('Visual notes (optional)'))
                            ->helperText(__('Subtle mood, light or seasonal context only — not premises details.'))
                            ->rows(3),
                        SpatieMediaLibraryFileUpload::make('location_images')
                            ->label(__('Location images'))
                            ->collection(GreplioVisual::COLLECTION_LOCATION_IMAGES)
                            ->image()
                            ->imageEditor()
                            ->multiple()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(5120)
                            ->helperText(__('Real images you approve for posts at this location. JPEG, PNG or WebP · max 5 MB.'))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @var array<string, array<string, mixed>|null>
     */
    private static array $scorecards = [];

    /**
     * @return array<string, mixed>|null
     */
    private static function scorecard(?Location $record): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($record === null || $tenant === null || $user === null) {
            return null;
        }

        $key = $tenant->id.':'.$user->id.':'.$record->id;

        if (array_key_exists($key, self::$scorecards)) {
            return self::$scorecards[$key];
        }

        try {
            return self::$scorecards[$key] = app(LocationScorecardService::class)->scorecardForLocation($tenant, $record, $user);
        } catch (AuthorizationException) {
            return self::$scorecards[$key] = null;
        }
    }

    /**
     * @return array<string, int|float|bool|string|null>
     */
    private static function metrics(?Location $record): array
    {
        return self::scorecard($record)['metrics'] ?? [];
    }

    private static function profileSyncText(?Location $record): string
    {
        $metrics = self::metrics($record);
        $status = $metrics['profile_sync_status'] ?? null;
        $lastSyncedAt = $metrics['profile_last_synced_at'] ?? null;

        if ($status === null && $lastSyncedAt === null) {
            return __('Not synced');
        }

        return trim(($status === null ? __('Synced') : str((string) $status)->headline()->toString()).($lastSyncedAt === null ? '' : ' - '.$lastSyncedAt));
    }
}
