<?php

namespace App\Filament\Dashboard\Resources\AiReplySettings;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\CreateAiReplySetting;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\EditAiReplySetting;
use App\Filament\Dashboard\Resources\AiReplySettings\Pages\ListAiReplySettings;
use App\Models\AiReplySetting;
use App\Models\Location;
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

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 11;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('AI Reply Settings'))
                    ->description(__('OpenAI API key is configured at platform level. It is not shown here. AI drafts are never auto-posted. Approval is required before publishing.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('location_id')
                                    ->label(__('Location Override'))
                                    ->options(fn (): array => Location::query()
                                        ->where('tenant_id', Filament::getTenant()->id)
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->toArray())
                                    ->searchable()
                                    ->placeholder(__('Tenant default')),
                                Toggle::make('enabled')
                                    ->label(__('Enable AI Drafts'))
                                    ->helperText(__('Creates drafts only. A person still reviews and publishes replies manually.'))
                                    ->default(false),
                                Select::make('provider')
                                    ->label(__('Provider'))
                                    ->options([
                                        AiReplySetting::PROVIDER_OPENAI => 'OpenAI',
                                    ])
                                    ->default(AiReplySetting::PROVIDER_OPENAI)
                                    ->required(),
                                TextInput::make('model')
                                    ->label(__('Model'))
                                    ->placeholder(__('Use platform default'))
                                    ->maxLength(120),
                                TextInput::make('prompt_version')
                                    ->label(__('Prompt Version'))
                                    ->default('v1')
                                    ->required()
                                    ->maxLength(50),
                                Select::make('reasoning_effort')
                                    ->label(__('Reasoning Effort'))
                                    ->options([
                                        'minimal' => 'Minimal',
                                        'low' => 'Low',
                                        'medium' => 'Medium',
                                        'high' => 'High',
                                    ])
                                    ->default('low'),
                                TextInput::make('max_output_tokens')
                                    ->label(__('Max Output Tokens'))
                                    ->numeric()
                                    ->minValue(1000)
                                    ->maxValue(6000),
                                TextInput::make('max_length')
                                    ->label(__('Max Reply Length'))
                                    ->numeric()
                                    ->minValue(200)
                                    ->maxValue(2000)
                                    ->default(900),
                                Select::make('seo_mode')
                                    ->label(__('SEO Mode'))
                                    ->options(AiReplySetting::seoModeOptions())
                                    ->default(AiReplySetting::SEO_BALANCED)
                                    ->required(),
                                TextInput::make('tone')
                                    ->label(__('Tone'))
                                    ->helperText(__('Short style note, such as warm, calm, professional.'))
                                    ->placeholder(__('Warm, calm, professional'))
                                    ->maxLength(80),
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
                                Placeholder::make('platform_key_notice')
                                    ->label(__('Platform Secret'))
                                    ->content(__('OpenAI API key is configured at platform level. It is not shown here.'))
                                    ->columnSpanFull(),
                                Placeholder::make('approval_notice')
                                    ->label(__('Publishing Safety'))
                                    ->content(__('AI drafts are never auto-posted. Approval is required before publishing.'))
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
                TextColumn::make('provider')
                    ->label(__('Provider'))
                    ->badge(),
                TextColumn::make('model')
                    ->label(__('Model'))
                    ->placeholder(__('Platform default'))
                    ->limit(40),
                TextColumn::make('seo_mode')
                    ->label(__('SEO Mode'))
                    ->badge(),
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
        return self::canManageAiReplySettings();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManageAiReplySettings() && $record->tenant_id === Filament::getTenant()->id;
    }

    public static function canDelete(Model $record): bool
    {
        return self::canManageAiReplySettings() && $record->tenant_id === Filament::getTenant()->id;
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
        return __('AI Replies');
    }

    public static function getPluralModelLabel(): string
    {
        return __('AI Reply Settings');
    }

    public static function getModelLabel(): string
    {
        return __('AI Reply Setting');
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
