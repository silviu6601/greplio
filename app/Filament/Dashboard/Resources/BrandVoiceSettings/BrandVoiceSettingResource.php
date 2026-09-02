<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings;

use App\Constants\BrandVoiceTone;
use App\Constants\GreplioVisual;
use App\Constants\IndustryBusinessType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\CreateBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\EditBrandVoiceSetting;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages\ListBrandVoiceSettings;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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

class BrandVoiceSettingResource extends Resource
{
    protected static ?string $model = BrandVoiceSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Business & reply style'))
                    ->description(__('Tell Greplio what kind of business this is and how replies should sound.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('industry')
                                    ->label(__('Business type'))
                                    ->helperText(__('Greplio uses this to choose safer reply examples and review language.'))
                                    ->options(IndustryBusinessType::options())
                                    ->default(fn (): string => self::industryForCurrentTenant())
                                    ->searchable()
                                    ->required(),
                                Select::make('tone')
                                    ->label(__('Tone'))
                                    ->helperText(__('Choose the overall style for review reply drafts.'))
                                    ->options(BrandVoiceTone::options())
                                    ->default(BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL)
                                    ->required(),
                            ]),
                        TagsInput::make('approved_phrases')
                            ->label(__('Approved phrases'))
                            ->default(fn (): array => self::aiReplySettingForCurrentTenant()->approved_phrases ?? [])
                            ->placeholder(__('Thank you for visiting us; We appreciate your feedback...'))
                            ->helperText(__('Phrases your team is comfortable using, such as Thank you for visiting.')),
                        TagsInput::make('forbidden_phrases')
                            ->label(__('Forbidden phrases'))
                            ->default(fn (): array => self::aiReplySettingForCurrentTenant()->forbidden_phrases ?? [])
                            ->placeholder(__('Do not mention private details, incentives, or guarantees...'))
                            ->helperText(__('Words or claims Greplio should avoid in draft replies.')),
                        Textarea::make('compliance_notes')
                            ->label(__('Compliance notes'))
                            ->helperText(__('Rules for sensitive topics, privacy, refunds, medical/legal claims, or escalation.'))
                            ->rows(4),
                        Textarea::make('default_apology_style')
                            ->label(__('Default apology style'))
                            ->helperText(__('Example: acknowledge the concern without admitting fault, then invite the customer to contact the team.'))
                            ->rows(3),
                    ])
                    ->columnSpanFull(),
                Section::make(__('AI draft rules'))
                    ->description(__('Choose when Greplio can create AI reply drafts.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('ai_enabled')
                                    ->label(__('Enable AI draft replies'))
                                    ->helperText(__('Creates drafts only. A person still reviews and publishes replies manually.'))
                                    ->default(fn (): bool => self::aiReplySettingForCurrentTenant()->enabled),
                                Select::make('ai_approval_mode')
                                    ->label(__('Approval mode'))
                                    ->options(AiReplySetting::approvalModeOptions())
                                    ->default(fn (): string => self::aiReplySettingForCurrentTenant()->approval_mode)
                                    ->required(),
                                TextInput::make('ai_require_approval_for_rating_lte')
                                    ->label(__('Require approval for ratings at or below'))
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(5)
                                    ->default(fn (): int => self::aiReplySettingForCurrentTenant()->require_approval_for_rating_lte),
                                Toggle::make('ai_allow_ai_for_high_risk')
                                    ->label(__('Allow AI for high-risk reviews'))
                                    ->default(fn (): bool => self::aiReplySettingForCurrentTenant()->allow_ai_for_high_risk),
                                Toggle::make('ai_allow_ai_for_critical_risk')
                                    ->label(__('Allow AI for critical-risk reviews'))
                                    ->default(fn (): bool => self::aiReplySettingForCurrentTenant()->allow_ai_for_critical_risk),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Publishing safety'))
                    ->schema([
                        Placeholder::make('publishing_safety')
                            ->label('')
                            ->content(__('AI drafts are never auto-posted. A person must review and publish replies manually.')),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Visuals & images'))
                    ->description(__('Optional visual style for post images. Choose real approved business/location images, or let Greplio generate topic-safe AI images in this style. Greplio never invents real premises, staff, products or results.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('visual_style')
                                    ->label(__('Visual style'))
                                    ->placeholder(__('Choose a visual direction'))
                                    ->options([
                                        'Warm and friendly' => __('Warm and friendly'),
                                        'Modern and premium' => __('Modern and premium'),
                                        'Clean and professional' => __('Clean and professional'),
                                        'Playful' => __('Playful'),
                                        'Minimal' => __('Minimal'),
                                        'Luxury' => __('Luxury'),
                                        'Natural' => __('Natural'),
                                        'Editorial' => __('Editorial'),
                                        'Lifestyle' => __('Lifestyle'),
                                    ]),
                                Select::make('image_tone')
                                    ->label(__('Image tone'))
                                    ->options([
                                        'Natural and welcoming' => __('Natural and welcoming'),
                                        'Bright and optimistic' => __('Bright and optimistic'),
                                        'Calm and premium' => __('Calm and premium'),
                                        'Warm and cozy' => __('Warm and cozy'),
                                        'Polished and urban' => __('Polished and urban'),
                                    ]),
                                Select::make('preferred_composition')
                                    ->label(__('Preferred composition'))
                                    ->options([
                                        'Editorial lifestyle' => __('Editorial lifestyle'),
                                        'Wide atmospheric' => __('Wide atmospheric'),
                                        'Close-up detail' => __('Close-up detail'),
                                        'Balanced portrait' => __('Balanced portrait'),
                                    ]),
                                Select::make('people_policy')
                                    ->label(__('People in images'))
                                    ->options([
                                        GreplioVisual::PEOPLE_NATURAL_LIFESTYLE => __('Natural lifestyle people'),
                                        GreplioVisual::PEOPLE_ADULTS => __('Adults only'),
                                        GreplioVisual::PEOPLE_FAMILIES => __('Adults and families'),
                                        GreplioVisual::PEOPLE_AVOID => __('Avoid people'),
                                    ]),
                                Select::make('environment_policy')
                                    ->label(__('Environment'))
                                    ->options([
                                        'indoor' => __('Indoor'),
                                        'outdoor' => __('Outdoor'),
                                        'both' => __('Indoor or outdoor'),
                                        'neutral' => __('Either'),
                                    ]),
                                Select::make('ai_image_policy')
                                    ->label(__('AI images'))
                                    ->options([
                                        GreplioVisual::AI_POLICY_AI_ALLOWED => __('AI images allowed when no matching image is available'),
                                        GreplioVisual::AI_POLICY_REAL_MEDIA_PREFERRED => __('Prefer my images, AI only as fallback'),
                                        GreplioVisual::AI_POLICY_NO_AI => __('No AI images'),
                                        GreplioVisual::AI_POLICY_NO_IMAGES => __('No post images'),
                                    ]),
                            ]),
                        TagsInput::make('preferred_subjects')
                            ->label(__('Preferred subjects'))
                            ->placeholder(__('Natural smiles, family moments, clean spaces...')),
                        TagsInput::make('brand_color_hints')
                            ->label(__('Color hints (optional)'))
                            ->placeholder(__('Teal, warm white, soft gray...')),
                        TagsInput::make('avoid_list')
                            ->label(__('Avoid in images'))
                            ->placeholder(__('Dark rooms, busy backgrounds...')),
                        Textarea::make('custom_visual_instructions')
                            ->label(__('Custom visual instructions (optional)'))
                            ->helperText(__('Describe visual preference, never real premises, staff or products.'))
                            ->rows(3),
                        SpatieMediaLibraryFileUpload::make('business_images')
                            ->label(__('Business images'))
                            ->collection(GreplioVisual::COLLECTION_BUSINESS_IMAGES)
                            ->image()
                            ->imageEditor()
                            ->multiple()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(5120)
                            ->helperText(__('Images you approve for posts, shared across locations. JPEG, PNG or WebP · max 5 MB.'))
                            ->columnSpanFull(),
                        SpatieMediaLibraryFileUpload::make('business_logo')
                            ->label(__('Logo (real asset only)'))
                            ->collection(GreplioVisual::COLLECTION_BUSINESS_LOGO)
                            ->image()
                            ->imageEditor()
                            ->multiple(false)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(2048)
                            ->helperText(__('Only your real logo. Greplio never generates logos.'))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('industry')
                    ->label(__('Business type'))
                    ->state(fn (): string => self::industryLabel())
                    ->badge(),
                TextColumn::make('tone')
                    ->label(__('Tone'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('approved_phrases')
                    ->label(__('Approved phrases'))
                    ->state(fn (BrandVoiceSetting $record): string => implode(', ', $record->approved_phrases ?? []))
                    ->limit(80),
                TextColumn::make('forbidden_phrases')
                    ->label(__('Forbidden phrases'))
                    ->state(fn (BrandVoiceSetting $record): string => implode(', ', $record->forbidden_phrases ?? []))
                    ->limit(80),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->emptyStateHeading(__('No Brand Voice saved yet'))
            ->emptyStateDescription(__('Brand Voice tells Greplio what kind of business this is, how reply drafts should sound, and when AI draft replies are allowed.'));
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

    public static function aiReplySettingForCurrentTenant(): AiReplySetting
    {
        if (Filament::getTenant() === null) {
            return new AiReplySetting;
        }

        return AiReplySetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereNull('location_id')
            ->first() ?? new AiReplySetting;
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

    public static function industryForCurrentTenant(): string
    {
        return self::currentIndustrySetting()?->industry ?? IndustryBusinessType::OTHER;
    }

    public static function industryLabel(): string
    {
        return IndustryBusinessType::options()[self::industryForCurrentTenant()] ?? __('Other');
    }

    public static function industrySourceLabel(): string
    {
        $setting = self::currentIndustrySetting();

        if ($setting === null) {
            return __('Default');
        }

        return ($setting->metadata['source'] ?? null) === 'suggested_from_first_location'
            ? __('Suggested from first Google location')
            : __('Manually selected');
    }

    private static function currentIndustrySetting(): ?IndustryOnboardingSetting
    {
        if (Filament::getTenant() === null) {
            return null;
        }

        return IndustryOnboardingSetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();
    }
}
