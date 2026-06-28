<?php

namespace App\Filament\Dashboard\Resources\AiReplySettings;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\CreateAiReplySetting;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\EditAiReplySetting;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\ListAiReplySettings;
use App\Models\AiReplySetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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
use Illuminate\Database\Eloquent\Model;

class AiReplySettingResource extends Resource
{
    protected static ?string $model = AiReplySetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 11;

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('AI Draft Rules'))
                    ->description(__('Control when Greplio creates AI reply drafts. Drafts are never auto-posted.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('enabled')
                                    ->label(__('Enable AI draft replies'))
                                    ->helperText(__('Creates drafts only. A person still reviews and publishes replies manually.'))
                                    ->default(false),
                                Select::make('approval_mode')
                                    ->label(__('Approval Mode'))
                                    ->options(AiReplySetting::approvalModeOptions())
                                    ->default(AiReplySetting::APPROVAL_ALWAYS_REVIEW)
                                    ->required(),
                                TextInput::make('require_approval_for_rating_lte')
                                    ->label(__('Require Approval Rating <='))
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(5)
                                    ->default(3),
                                Toggle::make('allow_ai_for_high_risk')
                                    ->label(__('Allow AI for High Risk'))
                                    ->default(true),
                                Toggle::make('allow_ai_for_critical_risk')
                                    ->label(__('Allow AI for Critical Risk'))
                                    ->default(false),
                                TagsInput::make('forbidden_phrases')
                                    ->label(__('Forbidden Phrases'))
                                    ->helperText(__('Words or claims Greplio should avoid in reply drafts.'))
                                    ->columnSpanFull(),
                                TagsInput::make('approved_phrases')
                                    ->label(__('Approved Phrases'))
                                    ->helperText(__('Phrases your team is comfortable using in public replies.'))
                                    ->columnSpanFull(),
                                Placeholder::make('approval_notice')
                                    ->label(__('Publishing Safety'))
                                    ->content(__('AI drafts are never auto-posted. A person must review and publish replies manually.'))
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Scope'))
                    ->state(fn (AiReplySetting $record): string => $record->location?->name ?? __('Tenant default'))
                    ->searchable(),
                IconColumn::make('enabled')
                    ->label(__('Enabled'))
                    ->boolean(),
                TextColumn::make('approval_mode')
                    ->label(__('Approval'))
                    ->badge(),
                TextColumn::make('updated_at')
                    ->label(__('Updated'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiReplySettings::route('/'),
            'create' => CreateAiReplySetting::route('/create'),
            'edit' => EditAiReplySetting::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->where('tenant_id', Filament::getTenant()->id);
    }

    public static function canCreate(): bool
    {
        return self::canManageAiReplySettings()
            && AiReplySetting::query()
                ->where('tenant_id', Filament::getTenant()->id)
                ->whereNull('location_id')
                ->doesntExist();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManageAiReplySettings() && $record->tenant_id === Filament::getTenant()->id;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return self::canManageAiReplySettings();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('AI Draft Rules');
    }

    public static function getPluralModelLabel(): string
    {
        return __('AI Draft Rules');
    }

    public static function getModelLabel(): string
    {
        return __('AI Draft Rules');
    }

    private static function canManageAiReplySettings(): bool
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
