<?php

namespace App\Filament\Dashboard\Resources\MonthlyValueReviews\Tables;

use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Models\WeeklyReport;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MonthlyValueReviewsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('period_start', 'desc')
            ->columns([
                TextColumn::make('period_start')
                    ->label(__('Month'))
                    ->state(function (WeeklyReport $record): string {
                        $facts = self::factsFor($record);

                        return (string) ($facts['period_label'] ?? $record->getRawOriginal('period_start') ?? '');
                    })
                    ->description(function (WeeklyReport $record): string {
                        $facts = self::factsFor($record);

                        return (string) ($facts['period_start'] ?? '').' – '.(string) ($facts['period_end'] ?? '');
                    }),
                TextColumn::make('facts.executive_summary.found')
                    ->label(__('What Greplio found'))
                    ->badge()
                    ->state(fn (WeeklyReport $record): int => count(self::factsFor($record)['executive_summary']['found'] ?? []))
                    ->color('info'),
                TextColumn::make('facts.needs_you.priority_title')
                    ->label(__('Needs you'))
                    ->state(fn (WeeklyReport $record): string => (string) (self::factsFor($record)['needs_you']['priority_title'] ?? __('Nothing needs you right now')))
                    ->wrap(),
                TextColumn::make('generated_at')
                    ->label(__('Generated'))
                    ->dateTime(config('app.datetime_format'))
                    ->toggleable(),
            ])
            ->recordUrl(fn (WeeklyReport $record): string => MonthlyValueReviewResource::getUrl('view', ['record' => $record]))
            ->actions([
                Action::make('view')
                    ->label(__('Open review'))
                    ->url(fn (WeeklyReport $record): string => MonthlyValueReviewResource::getUrl('view', ['record' => $record])),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function factsFor(WeeklyReport $record): array
    {
        return (array) ($record->facts ?? $record->metrics ?? []);
    }
}
