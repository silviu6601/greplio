<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Schemas;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Models\Location;
use App\Models\WeeklyReport;
use App\Services\Greplio\HqReportLocationScopeService;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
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
                            ->state(fn (WeeklyReport $record): string => self::scopedReport($record)->location_scope)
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
                            ->state(fn (WeeklyReport $record): string => self::formatSelectedLocations(self::scopedReport($record)))
                            ->columnSpanFull(),
                        TextEntry::make('summary_text')
                            ->label(__('Summary'))
                            ->state(fn (WeeklyReport $record): string => self::scopedReport($record)->summary_text)
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make(__('Metrics'))
                    ->schema([
                        TextEntry::make('metrics.total_new_reviews')
                            ->label(__('New Reviews'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['total_new_reviews'] ?? 0),
                        TextEntry::make('metrics.average_rating')
                            ->label(__('Average Rating'))
                            ->state(fn (WeeklyReport $record): float => self::scopedReport($record)->metrics['average_rating'] ?? 0.0),
                        TextEntry::make('metrics.unanswered_reviews')
                            ->label(__('Unanswered Reviews'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['unanswered_reviews'] ?? 0),
                        TextEntry::make('metrics.risky_reviews')
                            ->label(__('Risky Reviews'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['risky_reviews'] ?? 0),
                        TextEntry::make('metrics.open_risk_alerts')
                            ->label(__('Open Risk Alerts'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['open_risk_alerts'] ?? 0),
                        TextEntry::make('metrics.reply_drafts_needing_approval')
                            ->label(__('Drafts Need Approval'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['reply_drafts_needing_approval'] ?? 0),
                        TextEntry::make('metrics.reputation_tasks_completed')
                            ->label(__('Completed Tasks'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['reputation_tasks_completed'] ?? 0),
                        TextEntry::make('metrics.overdue_or_open_tasks')
                            ->label(__('Overdue/Open Tasks'))
                            ->state(fn (WeeklyReport $record): int => self::scopedReport($record)->metrics['overdue_or_open_tasks'] ?? 0),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make(__('Locations'))
                    ->schema([
                        ViewEntry::make('report_tables')
                            ->label(__('Readable Report Tables'))
                            ->view('greplio.hq-reports.report-tables')
                            ->viewData(fn (WeeklyReport $record): array => [
                                'report' => app(HqReportLocationScopeService::class)->reportForViewer(
                                    $record->loadMissing('tenant'),
                                    auth()->user(),
                                    Filament::getTenant(),
                                ),
                            ])
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Recommended Actions'))
                    ->schema([
                        TextEntry::make('recommended_actions')
                            ->label(__('Recommended Actions'))
                            ->state(function (WeeklyReport $record): string {
                                $actions = collect(self::scopedReport($record)->recommended_actions ?? [])
                                    ->map(fn (mixed $action): string => is_string($action)
                                        ? $action
                                        : trim((string) ($action['location'] ?? '').' — '.(string) ($action['reason'] ?? ''), " —\n"));

                                return $actions->implode("\n");
                            })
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

    private static function scopedReport(WeeklyReport $record): WeeklyReport
    {
        return app(HqReportLocationScopeService::class)->reportForViewer(
            $record->loadMissing('tenant'),
            auth()->user(),
            Filament::getTenant(),
        );
    }
}
