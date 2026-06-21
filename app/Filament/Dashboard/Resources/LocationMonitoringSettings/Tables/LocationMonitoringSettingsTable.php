<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings\Tables;

use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewSyncFrequency;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class LocationMonitoringSettingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                IconColumn::make('reviews_monitoring_enabled')
                    ->label(__('Reviews'))
                    ->boolean(),
                TextColumn::make('review_sync_frequency')
                    ->label(__('Review Frequency'))
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        ReviewSyncFrequency::TWICE_DAILY => __('Twice daily'),
                        ReviewSyncFrequency::WEEKLY => __('Weekly'),
                        default => __('Daily'),
                    })
                    ->badge(),
                TextColumn::make('review_depth')
                    ->label(__('Depth'))
                    ->sortable(),
                IconColumn::make('business_profile_monitoring_enabled')
                    ->label(__('Profile'))
                    ->boolean(),
                TextColumn::make('profile_sync_frequency')
                    ->label(__('Profile Frequency'))
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        ProfileSyncFrequency::WEEKLY => __('Weekly'),
                        default => __('Daily'),
                    })
                    ->badge(),
                IconColumn::make('new_review_alerts_enabled')
                    ->label(__('New Review Alerts'))
                    ->boolean(),
                IconColumn::make('alert_on_new_risky_reviews_enabled')
                    ->label(__('Risk Alerts'))
                    ->boolean(),
                TextColumn::make('alert_on_unanswered_reviews_after_hours')
                    ->label(__('Unanswered Hours'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ]);
    }
}
