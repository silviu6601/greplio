<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BusinessProfileSnapshotsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('business_name')
                    ->label(__('Business Name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->sortable(),
                TextColumn::make('review_count')
                    ->label(__('Reviews'))
                    ->sortable(),
                TextColumn::make('total_photos')
                    ->label(__('Photos'))
                    ->sortable(),
                TextColumn::make('primary_category')
                    ->label(__('Category'))
                    ->searchable()
                    ->toggleable(),
                IconColumn::make('has_website')
                    ->label(__('Website'))
                    ->state(fn ($record): bool => filled($record->website))
                    ->boolean(),
                IconColumn::make('has_phone')
                    ->label(__('Phone'))
                    ->state(fn ($record): bool => filled($record->phone))
                    ->boolean(),
                IconColumn::make('has_hours')
                    ->label(__('Hours'))
                    ->state(fn ($record): bool => filled($record->work_hours))
                    ->boolean(),
                TextColumn::make('synced_at')
                    ->label(__('Synced At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('synced_at', 'desc');
    }
}
