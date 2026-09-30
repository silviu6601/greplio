<?php

namespace App\Filament\Admin\Resources\MarketingContentPillars;

use App\Filament\Admin\Resources\MarketingContentPillars\Pages\ManageMarketingContentPillars;
use App\Models\MarketingContentPillar;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MarketingContentPillarResource extends Resource
{
    protected static ?string $model = MarketingContentPillar::class;

    protected static ?int $navigationSort = 7;

    public static function getModelLabel(): string
    {
        return __('Content pillar');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Content pillars');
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
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('key')->required()->maxLength(255)->unique(ignoreRecord: true),
            Textarea::make('description')->rows(3)->columnSpanFull(),
            TextInput::make('weight')->numeric()->default(10),
            TextInput::make('sort')->numeric()->default(0),
            Toggle::make('enabled')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('description')->limit(60)->wrap(),
                TextColumn::make('weight')->sortable(),
                IconColumn::make('enabled')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMarketingContentPillars::route('/'),
        ];
    }
}
