<?php

namespace App\Filament\Dashboard\Resources\LocationContentIdeas;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LocationContentIdeaResource extends Resource
{
    protected static ?string $model = LocationContentIdea::class;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('location_id')
                ->label(__('Location'))
                ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                ->required()
                ->columnSpanFull(),
            Textarea::make('content')
                ->label(__('Idea / business information'))
                ->helperText(__('What would you like Greplio to know or talk about? Example: "Sunday brunch starts September 6, available every Sunday 10:00–15:00."'))
                ->required()
                ->rows(5)
                ->maxLength(5000)
                ->columnSpanFull(),
            Select::make('source_type')
                ->label(__('Type'))
                ->options([
                    'business_information' => __('Business information'),
                    'service' => __('Service'),
                    'product' => __('Product'),
                    'offer' => __('Offer'),
                    'event' => __('Event'),
                    'update_news' => __('Update / News'),
                    'content_idea' => __('Content idea'),
                    'other' => __('Other'),
                ])
                ->default('content_idea')
                ->helperText(__('Used to classify the source and as AI context. One flexible form works for every type.'))
                ->columnSpanFull(),
            TextInput::make('source_url')
                ->label(__('Source URL'))
                ->url()
                ->helperText(__('Optional link where this information is published or confirmed.'))
                ->columnSpanFull(),
            SpatieMediaLibraryFileUpload::make('photos')
                ->label(__('Photos'))
                ->collection('idea_photos')
                ->multiple()
                ->image()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(10240)
                ->helperText(__('JPEG, PNG, or WebP. These photos can be reused when you create a Google post from this idea.'))
                ->columnSpanFull(),
            DatePicker::make('active_from')
                ->label(__('Active from')),
            DatePicker::make('active_until')
                ->label(__('Available until')),
            Select::make('priority')
                ->label(__('Priority'))
                ->options([
                    LocationContentIdea::PRIORITY_NORMAL => __('Normal'),
                    LocationContentIdea::PRIORITY_USE_SOON => __('Use soon'),
                ])
                ->default(LocationContentIdea::PRIORITY_NORMAL),
            Select::make('status')
                ->label(__('Status'))
                ->options([
                    LocationContentIdea::STATUS_AVAILABLE => __('Available'),
                    LocationContentIdea::STATUS_USED => __('Used'),
                    LocationContentIdea::STATUS_ARCHIVED => __('Archived'),
                ])
                ->default(LocationContentIdea::STATUS_AVAILABLE),
            Checkbox::make('confirmation')
                ->label(__('I confirm this information is accurate and approved for public marketing.'))
                ->dehydrated(false)
                ->required(fn (string $operation): bool => $operation === 'create')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('content')
                    ->label(__('Idea / Source'))
                    ->limit(90)
                    ->searchable(),
                TextColumn::make('source_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->replace('_', ' ')->headline()->toString()))
                    ->color('gray'),
                TextColumn::make('photo_count')
                    ->label(__('Photos'))
                    ->state(fn (LocationContentIdea $record): int => $record->getMedia('idea_photos')->count())
                    ->badge(),
                TextColumn::make('active_until')
                    ->label(__('Available until'))
                    ->date()
                    ->placeholder(__('No end date')),
                TextColumn::make('priority')
                    ->label(__('Priority'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === LocationContentIdea::PRIORITY_USE_SOON ? __('Use soon') : __('Normal'))
                    ->color(fn (string $state): string => $state === LocationContentIdea::PRIORITY_USE_SOON ? 'warning' : 'gray'),
                TextColumn::make('status_badge')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (LocationContentIdea $record): string => $record->displayStatus())
                    ->formatStateUsing(fn (string $state): string => __(str($state)->replace('_', ' ')->headline()->toString()))
                    ->color(fn (string $state): string => match ($state) {
                        'available' => 'success',
                        'used' => 'info',
                        'expired' => 'warning',
                        'archived' => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label(__('Added'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        LocationContentIdea::STATUS_AVAILABLE => __('Available'),
                        LocationContentIdea::STATUS_USED => __('Used'),
                        LocationContentIdea::STATUS_ARCHIVED => __('Archived'),
                    ]),
            ])
            ->recordActions([
                Action::make('createPost')
                    ->label(__('Create Google post'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->url(fn (LocationContentIdea $record): string => GooglePostResource::getUrl('create').'?idea_id='.$record->id),
                Action::make('editBusinessFacts')
                    ->label(__('Edit business facts'))
                    ->icon('heroicon-o-clipboard-document-list')
                    ->url(function (LocationContentIdea $record): string {
                        $plan = LocationGrowthPlan::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('location_id', $record->location_id)
                            ->first();

                        return $plan
                            ? LocationGrowthPlanResource::getUrl('edit', ['record' => $plan])
                            : LocationGrowthPlanResource::getUrl('create').'?location_id='.$record->location_id;
                    }),
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (LocationContentIdea $record): string => static::getUrl('edit', ['record' => $record])),
                Action::make('archive')
                    ->label(__('Archive'))
                    ->icon('heroicon-o-archive-box')
                    ->requiresConfirmation()
                    ->visible(fn (LocationContentIdea $record): bool => $record->status !== LocationContentIdea::STATUS_ARCHIVED)
                    ->action(function (LocationContentIdea $record): void {
                        $record->update(['status' => LocationContentIdea::STATUS_ARCHIVED]);
                    }),
                Action::make('markUsed')
                    ->label(__('Mark used'))
                    ->icon('heroicon-o-check-circle')
                    ->visible(fn (LocationContentIdea $record): bool => $record->status === LocationContentIdea::STATUS_AVAILABLE)
                    ->action(function (LocationContentIdea $record): void {
                        $record->update(['status' => LocationContentIdea::STATUS_USED]);
                    }),
            ])
            ->emptyStateHeading(__('No ideas yet'))
            ->emptyStateDescription(__('Add an idea or source, for example "We started Sunday brunch" or "We have live music every Friday", and Greplio can use it when preparing Google content.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLocationContentIdeas::route('/'),
            'create' => Pages\CreateLocationContentIdea::route('/create'),
            'edit' => Pages\EditLocationContentIdea::route('/{record}/edit'),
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
        // Step 24H.4 — contextual inside Google Posts → Sources.
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth');
    }

    public static function getNavigationLabel(): string
    {
        return __('Content sources');
    }

    public static function getModelLabel(): string
    {
        return __('Content source');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Content sources');
    }
}
