<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Tables;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\GreplioAlert;
use App\Services\Greplio\GreplioAlertService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class GreplioAlertsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review.rating')
                    ->label(__('Rating'))
                    ->placeholder('-')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : "{$state}/5")
                    ->sortable(),
                TextColumn::make('review.reviewer_name')
                    ->label(__('Reviewer'))
                    ->placeholder('-')
                    ->searchable()
                    ->limit(28),
                TextColumn::make('alert_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('metadata.risk_level')
                    ->label(__('Risk Level'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => self::labelState($state)),
                TextColumn::make('metadata.risk_score')
                    ->label(__('Risk Score'))
                    ->placeholder('-'),
                TextColumn::make('metadata.sentiment')
                    ->label(__('Sentiment'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => self::labelState($state)),
                TextColumn::make('metadata.complaint_categories')
                    ->label(__('Complaints'))
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => self::listState($state))
                    ->limit(40),
                TextColumn::make('metadata.topics')
                    ->label(__('Topics'))
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => self::listState($state))
                    ->limit(40),
                TextColumn::make('metadata.recommended_action')
                    ->label(__('Action'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => self::labelState($state)),
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->searchable()
                    ->limit(60),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertStatus::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Detected At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('resolved_at')
                    ->label(__('Resolved At'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('-')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('alert_type')
                    ->label(__('Type'))
                    ->options(GreplioAlertType::options()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(GreplioAlertStatus::options()),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('severity')
                    ->label(__('Severity'))
                    ->options(GreplioAlertSeverity::options()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('acknowledge')
                    ->label(__('Acknowledge'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status === GreplioAlertStatus::PENDING)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->acknowledge(Filament::getTenant(), $record)),
                Action::make('resolve')
                    ->label(__('Resolve'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status !== GreplioAlertStatus::RESOLVED)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->resolve(Filament::getTenant(), $record)),
                Action::make('reopen')
                    ->label(__('Reopen'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status === GreplioAlertStatus::RESOLVED)
                    ->action(fn (GreplioAlert $record) => $record->update([
                        'status' => GreplioAlertStatus::PENDING,
                        'resolved_at' => null,
                        'dismissed_at' => null,
                    ])),
                Action::make('viewReview')
                    ->label(__('View Review'))
                    ->visible(fn (GreplioAlert $record): bool => $record->review_id !== null)
                    ->url(fn (GreplioAlert $record): string => ReviewResource::getUrl('index', [
                        'tableSearch' => $record->review?->external_review_id ?? $record->review?->reviewer_name,
                    ])),
                Action::make('dismiss')
                    ->label(__('Dismiss'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status !== GreplioAlertStatus::DISMISSED)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->dismiss(Filament::getTenant(), $record)),
                DeleteAction::make()
                    ->visible(fn (GreplioAlert $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private static function listState(mixed $state): string
    {
        if (! is_array($state)) {
            return filled($state) ? (string) $state : '-';
        }

        return collect($state)
            ->filter(fn (mixed $value): bool => filled($value))
            ->map(fn (mixed $value): string => is_scalar($value)
                ? str((string) $value)->headline()->toString()
                : (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '-'))
            ->implode(', ') ?: '-';
    }

    private static function labelState(mixed $state): string
    {
        if ($state === null || $state === '') {
            return '-';
        }

        if (is_bool($state)) {
            return $state ? __('True') : __('False');
        }

        if (is_scalar($state)) {
            return __(str((string) $state)->headline()->toString());
        }

        return self::listState($state);
    }
}
