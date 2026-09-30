<?php

namespace App\Filament\Admin\Resources\MarketingProductFacts;

use App\Filament\Admin\Resources\MarketingProductFacts\Pages\ManageMarketingProductFacts;
use App\Models\MarketingProductFact;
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

class MarketingProductFactResource extends Resource
{
    protected static ?string $model = MarketingProductFact::class;

    protected static ?int $navigationSort = 8;

    public static function getModelLabel(): string
    {
        return __('Approved product fact');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Approved facts');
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
            Textarea::make('fact')->required()->rows(3)->columnSpanFull(),
            TextInput::make('key')->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('source')->maxLength(255)->helperText(__('Where the repository proves this fact.')),
            Toggle::make('enabled')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fact')->limit(80)->wrap()->searchable(),
                TextColumn::make('source')->limit(40)->toggleable(),
                IconColumn::make('enabled')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMarketingProductFacts::route('/'),
        ];
    }
}
