<?php

namespace App\Filament\Admin\Resources\MarketingForbiddenClaims;

use App\Filament\Admin\Resources\MarketingForbiddenClaims\Pages\ManageMarketingForbiddenClaims;
use App\Models\MarketingForbiddenClaim;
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

class MarketingForbiddenClaimResource extends Resource
{
    protected static ?string $model = MarketingForbiddenClaim::class;

    protected static ?int $navigationSort = 9;

    public static function getModelLabel(): string
    {
        return __('Forbidden claim');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Claim safety');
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
            TextInput::make('claim')->required()->maxLength(255)->columnSpanFull(),
            Textarea::make('reason')->rows(2)->columnSpanFull(),
            TextInput::make('key')->required()->maxLength(255)->unique(ignoreRecord: true),
            Toggle::make('enabled')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('claim')->limit(70)->wrap()->searchable(),
                TextColumn::make('reason')->limit(50)->wrap()->toggleable(),
                IconColumn::make('enabled')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMarketingForbiddenClaims::route('/'),
        ];
    }
}
