<?php

namespace App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages;

use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Str;

class ViewMonthlyValueReview extends ViewRecord
{
    protected static string $resource = MonthlyValueReviewResource::class;

    protected string $view = 'filament.dashboard.resources.monthly-value-reviews.view';

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->label(__('Download PDF'))
                ->icon('heroicon-o-document-arrow-down')
                ->action(fn () => $this->downloadPdf()),
            Action::make('print')
                ->label(__('Print'))
                ->icon('heroicon-o-printer')
                ->url(fn (): string => MonthlyValueReviewResource::getUrl('view', ['record' => $this->getRecord()]).'?print=1')
                ->openUrlInNewTab(),
        ];
    }

    public function review(): WeeklyReport
    {
        /** @var WeeklyReport $record */
        $record = $this->getRecord();

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        $review = $this->review();

        return (array) ($review->facts ?? $review->metrics ?? []);
    }

    public function tenant(): ?Tenant
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant ? $tenant : null;
    }

    public function linkFor(?string $key): ?string
    {
        $tenant = $this->tenant();
        if ($tenant === null || $key === null || $key === '') {
            return null;
        }

        return GreplioManagerWidget::linkUrlFor($key, $tenant);
    }

    public function reviewsUrl(): ?string
    {
        $tenant = $this->tenant();

        return $tenant !== null
            ? ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant)
            : null;
    }

    private function downloadPdf()
    {
        $review = $this->review();
        $pdf = Pdf::loadView('greplio.monthly-value-review-pdf', [
            'review' => $review,
            'facts' => $this->facts(),
            'links' => $this->linkMap(),
        ]);

        return response()->streamDownload(
            function () use ($pdf): void {
                echo $pdf->output();
            },
            Str::slug('greplio-monthly-review-'.((string) ($this->facts()['period_start'] ?? 'report'))).'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function linkMap(): array
    {
        return [
            'reviews' => $this->linkFor('reviews'),
            'google_posts' => $this->linkFor('google_posts'),
            'profile_health' => $this->linkFor('profile_health'),
            'local_visibility' => $this->linkFor('local_visibility'),
            'growth_and_issues' => $this->linkFor('growth_and_issues'),
            'locations' => $this->linkFor('locations'),
            'staff_tasks' => $this->linkFor('staff_tasks'),
            'risk_alerts' => $this->linkFor('risk_alerts'),
        ];
    }
}
