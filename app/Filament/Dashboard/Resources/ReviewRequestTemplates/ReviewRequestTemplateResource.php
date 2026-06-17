<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestTemplates;

use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestTemplateStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages\CreateReviewRequestTemplate;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages\EditReviewRequestTemplate;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages\ListReviewRequestTemplates;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRequestTemplate;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewRequestTemplateResource extends Resource
{
    protected static ?string $model = ReviewRequestTemplate::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 11;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Safe Review Request Template'))
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        Select::make('location_id')
                            ->label(__('Location'))
                            ->options(fn () => LocationScopedDashboardResource::locationOptions())
                            ->searchable()
                            ->nullable(),
                        Select::make('channel')->options(ReviewRequestChannel::options())->required()->live(),
                        Select::make('status')->options(ReviewRequestTemplateStatus::options())->default(ReviewRequestTemplateStatus::ACTIVE)->required(),
                        Toggle::make('is_default')->label(__('Default')),
                        TextInput::make('subject')->label(__('Email Subject'))->maxLength(255)->visible(fn ($get): bool => $get('channel') === ReviewRequestChannel::EMAIL),
                        Textarea::make('body')
                            ->required()
                            ->rows(6)
                            ->helperText(__('Must include {{Review Link}}. Ask for honest feedback only. Do not offer rewards or request 5-star reviews.'))
                            ->columnSpanFull(),
                        Textarea::make('compliance_notes')->rows(3)->columnSpanFull(),
                    ]),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('location.name')->label(__('Location'))->placeholder(__('Tenant-wide'))->sortable(),
                TextColumn::make('channel')->badge()->formatStateUsing(fn (string $state): string => ReviewRequestChannel::options()[$state] ?? $state),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => ReviewRequestTemplateStatus::options()[$state] ?? $state),
                IconColumn::make('is_default')->boolean(),
                TextColumn::make('updated_at')->dateTime(config('app.datetime_format'))->sortable(),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->where('tenant_id', Filament::getTenant()->id)
            ->where(function (Builder $query): void {
                $query->whereNull('location_id')
                    ->orWhereIn('location_id', LocationScopedDashboardResource::locationIds());
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRequestTemplates::route('/'),
            'create' => CreateReviewRequestTemplate::route('/create'),
            'edit' => EditReviewRequestTemplate::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Request Templates');
    }
}
