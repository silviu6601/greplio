<?php

namespace App\Filament\Admin\Resources\MarketingPosts;

use App\Constants\MarketingContentType;
use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostStatus;
use App\Constants\MarketingPostVariantStatus;
use App\Filament\Admin\Resources\MarketingPosts\Pages\CreateMarketingPost;
use App\Filament\Admin\Resources\MarketingPosts\Pages\EditMarketingPost;
use App\Filament\Admin\Resources\MarketingPosts\Pages\ListMarketingPosts;
use App\Jobs\Greplio\PublishMarketingPostJob;
use App\Models\MarketingContentPillar;
use App\Models\MarketingMedia;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Greplio → Admin → Marketing → Social posts.
 *
 * The whole admin panel is restricted to platform admins
 * (User::canAccessPanel), which is the server-side authorization boundary for
 * this resource as well.
 */
class MarketingPostResource extends Resource
{
    protected static ?string $model = MarketingPost::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'internal_title';

    public static function getModelLabel(): string
    {
        return __('Social post');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Social posts');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Marketing');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Content'))
                ->description(__('One core idea. Greplio generates platform-native variants from it.'))
                ->schema([
                    TextInput::make('internal_title')
                        ->label(__('Internal title'))
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Textarea::make('topic')
                        ->label(__('Topic / angle'))
                        ->rows(2)
                        ->columnSpanFull(),
                    Select::make('content_pillar_id')
                        ->label(__('Content pillar'))
                        ->options(fn (): array => MarketingContentPillar::query()->orderBy('sort')->pluck('name', 'id')->all())
                        ->searchable(),
                    Select::make('content_type')
                        ->label(__('Content type'))
                        ->options(MarketingContentType::options())
                        ->default(MarketingContentType::EDUCATIONAL->value),
                    Select::make('target_platforms')
                        ->label(__('Target channels'))
                        ->options(MarketingPlatform::options())
                        ->multiple()
                        ->required()
                        ->columnSpanFull(),
                    Textarea::make('core_copy')
                        ->label(__('Core message'))
                        ->rows(6)
                        ->columnSpanFull(),
                    TextInput::make('cta_text')
                        ->label(__('CTA text')),
                    TextInput::make('cta_url')
                        ->label(__('CTA URL'))
                        ->url(),
                    Textarea::make('hashtags_text')
                        ->label(__('Hashtags'))
                        ->helperText(__('Comma separated. Leave empty to use AI hashtags.'))
                        ->dehydrated(false)
                        ->formatStateUsing(fn (?MarketingPost $record): string => implode(', ', (array) ($record?->hashtags ?? [])))
                        ->columnSpanFull(),
                ])
                ->columns(2),

            Section::make(__('Media'))
                ->schema([
                    Toggle::make('generate_image_with_ai')
                        ->label(__('Generate an image with AI when generating copy'))
                        ->dehydrated(false)
                        ->default(false),
                    FileUpload::make('manual_image')
                        ->label(__('Upload an image'))
                        ->image()
                        ->disk('public')
                        ->directory('greplio/marketing/manual')
                        ->dehydrated(false),
                ])
                ->columns(2)
                ->collapsed(),

            Section::make(__('Publishing'))
                ->schema([
                    Select::make('status')
                        ->label(__('Status'))
                        ->options(fn (): array => collect(MarketingPostStatus::cases())
                            ->mapWithKeys(fn (MarketingPostStatus $status): array => [$status->value => $status->label()])
                            ->all())
                        ->default(MarketingPostStatus::DRAFT->value)
                        ->disabled(fn (?MarketingPost $record): bool => $record !== null && in_array($record->status, [
                            MarketingPostStatus::PUBLISHED->value,
                            MarketingPostStatus::PUBLISHING->value,
                        ], true))
                        ->dehydrated(),
                    DateTimePicker::make('scheduled_at')
                        ->label(__('Scheduled at'))
                        ->seconds(false)
                        ->timezone(fn (): string => MarketingSetting::current()->resolvedTimezone()),
                ])
                ->columns(2),

            Section::make(__('Platform variants'))
                ->description(__('Edit the per-channel copy. Empty variants are generated from the core message.'))
                ->schema([
                    Repeater::make('variants')
                        ->relationship()
                        ->schema([
                            Select::make('platform')
                                ->options(MarketingPlatform::options())
                                ->disabled()
                                ->dehydrated(),
                            TextInput::make('title')
                                ->label(__('Title'))
                                ->maxLength(255),
                            Textarea::make('text')
                                ->label(__('Copy'))
                                ->rows(5)
                                ->columnSpanFull(),
                            TextInput::make('first_comment')
                                ->label(__('First comment'))
                                ->columnSpanFull(),
                            Select::make('status')
                                ->options(collect(MarketingPostVariantStatus::cases())
                                    ->mapWithKeys(fn (MarketingPostVariantStatus $status): array => [$status->value => ucfirst($status->value)])
                                    ->all())
                                ->disabled(),
                        ])
                        ->columns(2)
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->columnSpanFull(),
                ])
                ->visible(fn (?MarketingPost $record): bool => $record !== null)
                ->collapsed(fn (?MarketingPost $record): bool => $record?->variants()->count() === 0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('internal_title')
                    ->label(__('Title'))
                    ->searchable()
                    ->wrap()
                    ->limit(70),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => MarketingPostStatus::tryFrom($state)?->label() ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        MarketingPostStatus::PUBLISHED->value => 'success',
                        MarketingPostStatus::FAILED->value, MarketingPostStatus::NEEDS_ATTENTION->value => 'danger',
                        MarketingPostStatus::SCHEDULED->value, MarketingPostStatus::PUBLISHING->value => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('pillar.name')
                    ->label(__('Pillar'))
                    ->toggleable(),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->toggleable(),
                TextColumn::make('target_platforms')
                    ->label(__('Channels'))
                    ->formatStateUsing(fn ($state): string => collect((array) $state)
                        ->map(fn (string $value): string => MarketingPlatform::tryFrom($value)?->label() ?? $value)
                        ->implode(', '))
                    ->toggleable(),
                TextColumn::make('scheduled_at')
                    ->label(__('Scheduled'))
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('published_at')
                    ->label(__('Published'))
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(MarketingPostStatus::cases())
                        ->mapWithKeys(fn (MarketingPostStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('content_pillar_id')
                    ->label(__('Pillar'))
                    ->relationship('pillar', 'name'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('publishNow')
                    ->label(__('Publish now'))
                    ->icon('heroicon-o-paper-airplane')
                    ->requiresConfirmation()
                    ->visible(fn (MarketingPost $record): bool => in_array($record->status, [
                        MarketingPostStatus::DRAFT->value,
                        MarketingPostStatus::READY->value,
                        MarketingPostStatus::NEEDS_ATTENTION->value,
                        MarketingPostStatus::FAILED->value,
                    ], true))
                    ->action(function (MarketingPost $record): void {
                        $record->forceFill(['status' => MarketingPostStatus::SCHEDULED->value])->save();
                        PublishMarketingPostJob::dispatch($record->getKey());
                    }),
                Action::make('retry')
                    ->label(__('Retry failed publish'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (MarketingPost $record): bool => in_array($record->status, [
                        MarketingPostStatus::FAILED->value,
                        MarketingPostStatus::NEEDS_ATTENTION->value,
                    ], true) && filled($record->bundle_post_id))
                    ->action(function (MarketingPost $record): void {
                        $result = app(MarketingBundleSocialService::class)->retry($record);
                        Notification::make()
                            ->title($result['ok'] ? __('Retry submitted') : __('Retry failed'))
                            ->body($result['error'] ?? $result['status'])
                            ->{$result['ok'] ? 'success' : 'danger'}()
                            ->send();
                    }),
                Action::make('reconcile')
                    ->label(__('Sync remote state'))
                    ->icon('heroicon-o-arrow-path-rounded-square')
                    ->visible(fn (MarketingPost $record): bool => filled($record->bundle_post_id))
                    ->action(function (MarketingPost $record): void {
                        $result = app(MarketingBundleSocialService::class)->reconcile($record);
                        Notification::make()
                            ->title($result['ok'] ? __('Remote state synced') : __('Sync failed'))
                            ->body($result['status'])
                            ->{$result['ok'] ? 'success' : 'danger'}()
                            ->send();
                    }),
                DeleteAction::make()
                    ->visible(fn (MarketingPost $record): bool => blank($record->bundle_post_id)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->visible(fn (): bool => false),
                ]),
            ]);
    }

    /**
     * @return array<int, string>
     */
    public static function platformsFor(Get $get): array
    {
        $value = $get('target_platforms');

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['pillar', 'variants', 'media']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMarketingPosts::route('/'),
            'create' => CreateMarketingPost::route('/create'),
            'edit' => EditMarketingPost::route('/{record}/edit'),
        ];
    }

    public static function mediaModel(): string
    {
        return MarketingMedia::class;
    }
}
