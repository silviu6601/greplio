<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\CreateBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\EditBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\ListBrandVoiceSettings;
use App\Models\BrandVoiceSetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BrandVoiceSettingResource extends Resource
{
    protected static ?string $model = BrandVoiceSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Brand Voice'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('tone')
                                    ->label(__('Tone'))
                                    ->options(BrandVoiceTone::options())
                                    ->required(),
                                Select::make('response_length_preference')
                                    ->label(__('Response Length'))
                                    ->options(BrandVoiceResponseLength::options())
                                    ->required(),
                            ]),
                        TagsInput::make('approved_phrases')
                            ->label(__('Approved Phrases')),
                        TagsInput::make('forbidden_phrases')
                            ->label(__('Forbidden Phrases')),
                        Textarea::make('compliance_notes')
                            ->label(__('Compliance Notes'))
                            ->rows(4),
                        Textarea::make('default_apology_style')
                            ->label(__('Default Apology Style'))
                            ->rows(3),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tone')
                    ->label(__('Tone'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('response_length_preference')
                    ->label(__('Response Length'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('approved_phrases')
                    ->label(__('Approved Phrases'))
                    ->state(fn (BrandVoiceSetting $record): string => implode(', ', $record->approved_phrases ?? []))
                    ->limit(80),
                TextColumn::make('forbidden_phrases')
                    ->label(__('Forbidden Phrases'))
                    ->state(fn (BrandVoiceSetting $record): string => implode(', ', $record->forbidden_phrases ?? []))
                    ->limit(80),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBrandVoiceSettings::route('/'),
            'create' => CreateBrandVoiceSetting::route('/create'),
            'edit' => EditBrandVoiceSetting::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Filament::getTenant()->id);
    }

    public static function canCreate(): bool
    {
        return self::canManageBrandVoice()
            && BrandVoiceSetting::query()
                ->where('tenant_id', Filament::getTenant()->id)
                ->doesntExist();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManageBrandVoice() && $record->tenant_id === Filament::getTenant()->id;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return self::canManageBrandVoice();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Brand Voice');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Brand Voice');
    }

    public static function getModelLabel(): string
    {
        return __('Brand Voice');
    }

    private static function canManageBrandVoice(): bool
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
