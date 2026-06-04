<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Schemas;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Models\Location;
use App\Models\WeeklyReport;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class WeeklyReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Summary'))
                    ->schema([
                        TextEntry::make('period_type')
                            ->label(__('Period Type'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => ReportPeriodType::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('location_scope')
                            ->label(__('Location Scope'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => ReportLocationScope::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('period_start')
                            ->label(__('Period Start'))
                            ->date(),
                        TextEntry::make('period_end')
                            ->label(__('Period End'))
                            ->date(),
                        TextEntry::make('generated_at')
                            ->label(__('Generated At'))
                            ->dateTime(config('app.datetime_format')),
                        TextEntry::make('selected_locations')
                            ->label(__('Selected Locations'))
                            ->state(fn (WeeklyReport $record): string => self::formatSelectedLocations($record))
                            ->columnSpanFull(),
                        TextEntry::make('summary_text')
                            ->label(__('Summary'))
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make(__('Metrics'))
                    ->schema([
                        TextEntry::make('metrics.total_new_reviews')
                            ->label(__('New Reviews')),
                        TextEntry::make('metrics.average_rating')
                            ->label(__('Average Rating')),
                        TextEntry::make('metrics.unanswered_reviews')
                            ->label(__('Unanswered Reviews')),
                        TextEntry::make('metrics.risky_reviews')
                            ->label(__('Risky Reviews')),
                        TextEntry::make('metrics.open_risk_alerts')
                            ->label(__('Open Risk Alerts')),
                        TextEntry::make('metrics.reply_drafts_needing_approval')
                            ->label(__('Drafts Need Approval')),
                        TextEntry::make('metrics.reputation_tasks_completed')
                            ->label(__('Completed Tasks')),
                        TextEntry::make('metrics.overdue_or_open_tasks')
                            ->label(__('Overdue/Open Tasks')),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make(__('Locations'))
                    ->schema([
                        TextEntry::make('best_performing_locations')
                            ->label(__('Best Performing Locations'))
                            ->state(fn (WeeklyReport $record): string => self::formatLocations($record->metrics['best_performing_locations'] ?? [])),
                        TextEntry::make('weakest_riskiest_locations')
                            ->label(__('Weakest/Riskiest Locations'))
                            ->state(fn (WeeklyReport $record): string => self::formatLocations($record->metrics['weakest_riskiest_locations'] ?? [])),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make(__('Recommended Actions'))
                    ->schema([
                        TextEntry::make('recommended_actions')
                            ->label(__('Recommended Actions'))
                            ->state(fn (WeeklyReport $record): string => implode("\n", $record->recommended_actions ?? []))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $locations
     */
    private static function formatLocations(array $locations): string
    {
        if ($locations === []) {
            return '-';
        }

        return collect($locations)
            ->map(fn (array $location): string => sprintf(
                '%s: score %d, %.2f avg, %d new, %d risky, %d alerts',
                $location['location_name'],
                $location['score'],
                $location['average_rating'],
                $location['new_reviews'],
                $location['risky_reviews'],
                $location['open_risk_alerts'],
            ))
            ->implode("\n");
    }

    private static function formatSelectedLocations(WeeklyReport $record): string
    {
        if ($record->location_scope === ReportLocationScope::ALL) {
            return __('All Locations');
        }

        $locationIds = $record->location_ids ?? [];

        if ($locationIds === []) {
            return '-';
        }

        return Location::query()
            ->where('tenant_id', $record->tenant_id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->pluck('name')
            ->implode(', ');
    }
}
