<?php

namespace App\Filament\Dashboard\Resources\IndustryOnboardingSettings;

use App\Constants\IndustryBusinessType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages\CreateIndustryOnboardingSetting;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages\EditIndustryOnboardingSetting;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages\ListIndustryOnboardingSettings;
use App\Models\IndustryOnboardingSetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class IndustryOnboardingSettingResource extends Resource
{
    protected static ?string $model = IndustryOnboardingSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 20;

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Business Type Defaults'))
                    ->description(__('Choose the business type so Greplio can start with better risk keywords, templates, tone, and task ideas.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('industry')
                                    ->label(__('Industry / Business Type'))
                                    ->helperText(__('Industry changes risk words, reply examples, tasks, and review request language. Pick the closest match.'))
                                    ->options(IndustryBusinessType::options())
                                    ->searchable()
                                    ->required(),
                                Toggle::make('apply_brand_voice_defaults')
                                    ->label(__('Apply Reply Style Defaults'))
                                    ->default(true)
                                    ->helperText(__('Existing reply style settings are preserved unless overwrite is enabled.')),
                                Toggle::make('overwrite_brand_voice')
                                    ->label(__('Overwrite Existing Reply Style'))
                                    ->helperText(__('Leave this off if your team already customized reply style.'))
                                    ->default(false),
                                Textarea::make('compliance_notes')
                                    ->label(__('Compliance Notes'))
                                    ->helperText(__('Greplio fills this from the selected business type defaults.'))
                                    ->rows(3)
                                    ->disabled()
                                    ->dehydrated(false),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('industry')
                    ->label(__('Industry'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => IndustryBusinessType::options()[$state] ?? str($state)->headline()->toString()),
                TextColumn::make('default_brand_voice_tone')
                    ->label(__('Brand Tone'))
                    ->badge(),
                TextColumn::make('default_risk_keywords')
                    ->label(__('Risk Keywords'))
                    ->state(fn (IndustryOnboardingSetting $record): string => implode(', ', $record->default_risk_keywords ?? []))
                    ->limit(80),
                TextColumn::make('applied_at')
                    ->label(__('Applied At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->emptyStateHeading(__('No business type defaults chosen yet'))
            ->emptyStateDescription(__('Business type defaults help Greplio choose safer defaults for risk alerts, reply tone, templates, QR wording, and task ideas. Choose the closest business type now; you can adjust reply style afterward.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIndustryOnboardingSettings::route('/'),
            'create' => CreateIndustryOnboardingSetting::route('/create'),
            'edit' => EditIndustryOnboardingSetting::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Filament::getTenant()->id);
    }

    public static function canCreate(): bool
    {
        return self::canManageIndustryOnboarding()
            && IndustryOnboardingSetting::query()
                ->where('tenant_id', Filament::getTenant()->id)
                ->doesntExist();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManageIndustryOnboarding() && $record->tenant_id === Filament::getTenant()->id;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return self::canManageIndustryOnboarding();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Business Type Defaults');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Business Type Defaults');
    }

    public static function getModelLabel(): string
    {
        return __('Business Type Defaults');
    }

    private static function canManageIndustryOnboarding(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }
}
