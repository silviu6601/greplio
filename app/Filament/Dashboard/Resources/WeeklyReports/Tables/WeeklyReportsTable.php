<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Tables;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Models\WeeklyReport;
use App\Services\Greplio\HqReportLocationScopeService;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WeeklyReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('period_type')
                    ->label(__('Period Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReportPeriodType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('location_scope')
                    ->label(__('Location Scope'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReportLocationScope::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('period_start')
                    ->label(__('Period Start'))
                    ->date()
                    ->sortable(),
                TextColumn::make('period_end')
                    ->label(__('Period End'))
                    ->date()
                    ->sortable(),
                TextColumn::make('total_new_reviews')
                    ->label(__('New Reviews'))
                    ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['total_new_reviews'] ?? 0),
                TextColumn::make('average_rating')
                    ->label(__('Avg Rating'))
                    ->state(fn (WeeklyReport $record): string => number_format(self::scopedReport($record)->metrics['average_rating'] ?? 0, 2)),
                TextColumn::make('open_risk_alerts')
                    ->label(__('Open Alerts'))
                    ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['open_risk_alerts'] ?? 0),
                TextColumn::make('reply_drafts_needing_approval')
                    ->label(__('Drafts Need Approval'))
                    ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['reply_drafts_needing_approval'] ?? 0),
                TextColumn::make('generated_at')
                    ->label(__('Generated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading(__('No HQ reports yet'))
            ->emptyStateDescription(__('HQ reports summarize review volume, ratings, open alerts, reply drafts, tasks, and location rankings. They are most useful after you add at least one location and sync review/profile data. Generate a report when you want a leadership summary.'))
            ->defaultSort('generated_at', 'desc');
    }

    private static function scopedReport(WeeklyReport $record): WeeklyReport
    {
        return app(HqReportLocationScopeService::class)->reportForViewer(
            $record->loadMissing('tenant'),
            auth()->user(),
            Filament::getTenant(),
        );
    }
}
