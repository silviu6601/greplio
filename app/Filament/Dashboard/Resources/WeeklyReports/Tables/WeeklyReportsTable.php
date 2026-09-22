<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Tables;

use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\Reports\ReportPeriodCanonicalizer;
use App\Services\Greplio\Reports\ReportViewService;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Step 33B — the full report archive (secondary surface).
 *
 * Legacy and overlapping reports stay accessible, but the columns speak the
 * customer vocabulary (period · scope · type · status · generated · delivered)
 * and canonical/weekly/monthly reports are the default view.
 */
class WeeklyReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('period')
                    ->label(__('Period'))
                    ->state(fn (WeeklyReport $record): string => app(ReportViewService::class)->formatDate($record->getAttribute('period_start')).' – '.app(ReportViewService::class)->formatDate($record->getAttribute('period_end')))
                    ->sortable(['period_start']),
                TextColumn::make('scope')
                    ->label(__('Scope'))
                    ->state(fn (WeeklyReport $record): string => app(ReportViewService::class)->scopeLabel($record)),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->badge()
                    ->state(fn (WeeklyReport $record): string => app(ReportViewService::class)->typeLabel($record)),
                TextColumn::make('origin')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (WeeklyReport $record): string => app(ReportViewService::class)->originLabel($record))
                    ->color(fn (WeeklyReport $record): string => app(ReportViewService::class)->originLabel($record) === __('Manual') ? 'gray' : 'success'),
                TextColumn::make('canonical')
                    ->label(__('Canonical'))
                    ->badge()
                    ->state(fn (WeeklyReport $record): string => app(ReportPeriodCanonicalizer::class)->isCanonicalPeriod($record)
                        ? __('Canonical')
                        : __('Other'))
                    ->color(fn (WeeklyReport $record): string => app(ReportPeriodCanonicalizer::class)->isCanonicalPeriod($record) ? 'success' : 'gray'),
                TextColumn::make('generated_at')
                    ->label(__('Generated'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('delivery')
                    ->label(__('Delivered'))
                    ->badge()
                    ->state(function (WeeklyReport $record): string {
                        $deliveries = WeeklyReportDelivery::query()
                            ->where('weekly_report_id', $record->id)
                            ->pluck('status');

                        return $deliveries->isEmpty() ? __('Not sent') : $deliveries->unique()->implode(' / ');
                    })
                    ->color(fn (string $state): string => $state === __('Not sent') ? 'gray' : 'warning'),
            ])
            ->filters([
                SelectFilter::make('family')
                    ->label(__('Report type'))
                    ->options([
                        'canonical' => __('Canonical reports'),
                        'weekly' => __('Weekly'),
                        'monthly' => __('Monthly'),
                        'legacy' => __('Earlier formats'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        $canonicalizer = app(ReportPeriodCanonicalizer::class);

                        if ($value === null || $value === '') {
                            return $query;
                        }

                        $reports = $query->get();

                        $ids = $reports->filter(function (WeeklyReport $report) use ($value, $canonicalizer): bool {
                            return match ($value) {
                                'canonical' => $canonicalizer->isCanonicalPeriod($report),
                                'weekly' => $canonicalizer->family($report) === 'weekly',
                                'monthly' => $canonicalizer->family($report) === 'monthly',
                                'legacy' => $canonicalizer->origin($report) === ReportPeriodCanonicalizer::ORIGIN_LEGACY,
                                default => true,
                            };
                        })->pluck('id')->all();

                        return $query->whereIn('weekly_reports.id', $ids === [] ? [-1] : $ids);
                    }),
            ])
            ->recordActions([
                Action::make('open')
                    ->label(__('Open'))
                    ->icon('heroicon-o-document-text')
                    ->url(fn (WeeklyReport $record): string => WeeklyReportResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('period_start', 'desc')
            ->heading(__('All reports'))
            ->description(__('Canonical weekly and monthly reviews first; earlier formats stay available.'))
            ->emptyStateHeading(__('No reports yet'))
            ->emptyStateDescription(__('Greplio generates reports automatically, or you can generate one from Reports.'));
    }
}
