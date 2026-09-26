<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Pages;

use App\Constants\ReportPeriodType;
use App\Filament\Dashboard\Pages\Reports;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Mail\Greplio\HqReportMail;
use App\Models\WeeklyReport;
use App\Services\Greplio\HqReportLocationScopeService;
use App\Services\Greplio\Reports\GreplioExecutiveBusinessReviewService;
use App\Services\Greplio\Reports\ReportViewService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ViewWeeklyReport extends ViewRecord
{
    protected static string $resource = WeeklyReportResource::class;

    public function getTitle(): string
    {
        return __('Weekly Report');
    }

    public function getHeading(): string
    {
        return __('Weekly Report');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            Reports::getUrl() => __('Reports'),
            WeeklyReportResource::getUrl(tenant: Filament::getTenant()) => __('Report History'),
            __('Weekly Report'),
        ];
    }

    /**
     * Step 33B — the report detail data contract (deterministic, no AI call).
     *
     * @return array<string, mixed>
     */
    public function executiveReport(): array
    {
        /** @var WeeklyReport $record */
        $record = $this->getRecord()->loadMissing('tenant');

        return app(ReportViewService::class)->forStoredReport($record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->label(__('Download PDF'))
                ->icon('heroicon-o-document-arrow-down')
                ->action(fn () => $this->downloadPdf()),
            Action::make('emailReport')
                ->label(__('Email Report'))
                ->icon('heroicon-o-envelope')
                ->schema([
                    TextInput::make('recipient')
                        ->label(__('Recipient'))
                        ->email()
                        ->required()
                        ->default(fn (): ?string => auth()->user()?->email),
                ])
                ->requiresConfirmation()
                ->modalDescription(__('Send this HQ report as a PDF attachment. Raw provider payloads and secrets are never included.'))
                ->action(function (array $data): void {
                    $report = $this->safeReport();
                    Mail::to($data['recipient'])->send(new HqReportMail(
                        $report,
                        $this->pdfBytes($report),
                        $this->pdfFilename($report),
                    ));

                    Notification::make()
                        ->title(__('HQ report email queued.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    private function downloadPdf()
    {
        $report = $this->safeReport();
        $pdf = Pdf::loadView($this->pdfView($report), $this->pdfData($report));

        return response()->streamDownload(
            function () use ($pdf): void {
                echo $pdf->output();
            },
            $this->pdfFilename($report),
            ['Content-Type' => 'application/pdf'],
        );
    }

    private function pdfBytes(WeeklyReport $report): string
    {
        return Pdf::loadView($this->pdfView($report), $this->pdfData($report))->output();
    }

    /**
     * Step 43 — the Executive Business Review reuses the existing PDF pipeline
     * with its own concise executive layout.
     */
    private function pdfView(WeeklyReport $report): string
    {
        return (string) $report->period_type === ReportPeriodType::EXECUTIVE_REVIEW
            ? 'greplio.hq-reports.executive-business-review-pdf'
            : 'greplio.hq-reports.pdf';
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfData(WeeklyReport $report): array
    {
        if ((string) $report->period_type !== ReportPeriodType::EXECUTIVE_REVIEW) {
            return ['report' => $report];
        }

        return [
            'report' => $report,
            'review' => app(GreplioExecutiveBusinessReviewService::class)->viewModelFor($report->loadMissing('tenant')),
        ];
    }

    private function pdfFilename(WeeklyReport $report): string
    {
        return Str::slug('greplio-hq-report-'.app(ReportViewService::class)->formatDate($report->getAttribute('period_start')).'-'.app(ReportViewService::class)->formatDate($report->getAttribute('period_end'))).'.pdf';
    }

    private function safeReport(): WeeklyReport
    {
        /** @var WeeklyReport $record */
        $record = $this->getRecord();

        return app(HqReportLocationScopeService::class)->reportForViewer(
            $record->loadMissing('tenant'),
            auth()->user(),
            Filament::getTenant(),
        );
    }
}
