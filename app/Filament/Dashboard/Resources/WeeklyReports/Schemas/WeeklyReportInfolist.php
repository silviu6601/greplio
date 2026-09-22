<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Schemas;

use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;

/**
 * Step 33B — the report detail is the customer-facing vNext contract.
 *
 * The legacy analyst metric dump (risk counts, arbitrary ranking and raw
 * metric tables) is gone from the customer view; audit-only baseline detail
 * stays behind the collapsed "Measurement details" block inside the view.
 */
class WeeklyReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewEntry::make('executive_report')
                    ->hiddenLabel()
                    ->view('greplio.reports.executive-report')
                    ->columnSpanFull(),
            ]);
    }
}
