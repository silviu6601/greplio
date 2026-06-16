<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Tables;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\BusinessProfileSnapshot;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class BusinessProfileSnapshotsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->tooltip(__('The monitored location this item belongs to.'))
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
                    ->tooltip(__('When Greplio last imported data for this item.'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('deleteSnapshot')
                    ->label(__('Delete Snapshot'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('This deletes only the selected synced Business Profile snapshot. It does not delete the location or reviews.'))
                    ->action(function (BusinessProfileSnapshot $record): void {
                        if ($record->tenant_id !== Filament::getTenant()->id) {
                            return;
                        }

                        $record->delete();

                        Notification::make()
                            ->title(__('Business Profile snapshot deleted.'))
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('deleteSelectedSnapshots')
                        ->label(__('Delete Selected Snapshots'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription(__('This deletes selected synced Business Profile snapshots only. Locations, reviews, and sync history are kept.'))
                        ->action(function (Collection $records): void {
                            $deleted = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

                                $record->delete();
                                $deleted++;
                            }

                            Notification::make()
                                ->title(__('Deleted: :deleted. Skipped: :skipped.', [
                                    'deleted' => $deleted,
                                    'skipped' => $skipped,
                                ]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->emptyStateHeading(__('No Google profile connected yet'))
            ->emptyStateDescription(__('Connect a Google Business Profile to sync official profile rating, total reviews, recent reviews, and profile status. Connected Google profile data powers rating, review total, and recent review visibility.'))
            ->emptyStateActions([
                Action::make('connectGoogleProfile')
                    ->label(__('Connect Google Business Profile'))
                    ->url(fn (): string => LocationResource::getUrl('add-from-google'))
                    ->button(),
                Action::make('viewLocations')
                    ->label(__('View locations'))
                    ->url(fn (): string => LocationResource::getUrl('index')),
            ])
            ->defaultSort('synced_at', 'desc');
    }
}
