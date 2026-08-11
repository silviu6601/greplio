<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Review;
use App\Services\Greplio\AiReplySettingsResolver;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\ReviewReportabilityService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ListReviewReportabilityAnalyses extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'reportable_reviews';

    protected static string $resource = ReviewReportabilityAnalysisResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $threshold = ReviewReportabilityAnalysisResource::resolveThreshold();
        $includeAbove = request()->boolean('include_above_threshold', false);
        $query = static::getResource()::getEloquentQuery();

        $total = (clone $query)->count();
        $best = (clone $query)->whereIn('status', [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ])->count();
        $possible = (clone $query)->where('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW)->count();
        $unlikely = (clone $query)->whereIn('status', [
            ReviewReportabilityStatus::NOT_REPORTABLE,
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            ReviewReportabilityStatus::NOT_CHECKED,
        ])->count();

        $parts = ["{$total} ".__('analyzed')];

        if ($possible > 0) {
            $parts[] = "{$possible} ".__('possible');
        }

        if ($unlikely > 0) {
            $parts[] = "{$unlikely} ".__('unlikely');
        }

        $summary = implode(' · ', $parts);

        $thresholdLine = $includeAbove
            ? __('Showing all ratings (above-threshold filter enabled).')
            : __('Default queue: ≤ :threshold stars', ['threshold' => $threshold]);

        $summary = $thresholdLine."\n".$summary;

        if ($total > 0 && $best === 0) {
            $summary .= "\n".__('No strong candidates right now. Possible and unlikely rows are still shown so you can inspect weak cases or prepare public replies.');
        }

        $summary .= "\n".__('Greplio uses your Brand Voice approval threshold to decide which reviews appear in this reportability queue.');

        return new HtmlString($summary.$this->getInlineHelpLink());
    }

    public function getDefaultActiveTab(): string
    {
        $query = static::getResource()::getEloquentQuery();

        if ($query->clone()->whereIn('status', [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE])->exists()) {
            return 'best_candidates';
        }

        if ($query->clone()->where('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW)->exists()) {
            return 'possible';
        }

        if ($query->clone()->whereIn('status', [
            ReviewReportabilityStatus::NOT_REPORTABLE,
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            ReviewReportabilityStatus::NOT_CHECKED,
        ])->exists()) {
            return 'unlikely';
        }

        return 'all';
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            Action::make('refreshGooglePolicyCache')
                ->label(__('Refresh Google policy cache'))
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->action(function (GooglePolicyValidationService $policyValidationService): void {
                    $policyValidationService->refresh(false, true);

                    Notification::make()
                        ->success()
                        ->title(__('Google policy cache refreshed.'))
                        ->send();
                }),
            Action::make('analyzeLowRatingReviews')
                ->label(__('Analyze Reportability'))
                ->icon('heroicon-o-sparkles')
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->searchable()
                        ->placeholder(__('All locations')),
                    Select::make('rating_max')
                        ->label(__('Maximum Rating'))
                        ->options([
                            1 => '1',
                            2 => '2',
                            3 => '3',
                            4 => '4',
                            5 => '5',
                        ])
                        ->default(fn (): int => app(AiReplySettingsResolver::class)->resolve(Filament::getTenant())->requireApprovalForRatingLte ?? 3)
                        ->required(),
                ])
                ->action(function (array $data, ReviewReportabilityService $service): void {
                    $counts = $service->emptyCounts();

                    $locations = LocationScopedDashboardResource::locations()
                        ->when(filled($data['location_id'] ?? null), fn (Builder $query): Builder => $query->whereKey($data['location_id']))
                        ->orderBy('name')
                        ->get();

                    foreach ($locations as $location) {
                        $locationCounts = $service->analyzeLowRatingReviewsForLocation($location, [
                            'rating_max' => (int) $data['rating_max'],
                            'force' => true,
                            'provider' => null,
                        ]);

                        foreach ($counts as $key => $value) {
                            $counts[$key] = $value + ($locationCounts[$key] ?? 0);
                        }
                    }

                    Notification::make()
                        ->success()
                        ->title(__('Checked: :checked. Analyzed: :analyzed. Skipped: :skipped.', [
                            'checked' => $counts['checked'],
                            'analyzed' => $counts['analyzed'],
                            'skipped' => $counts['skipped'],
                        ]))
                        ->send();
                }),
            Action::make('checkReportabilityForReview')
                ->label(__('Check reportability'))
                ->icon('heroicon-o-flag')
                ->schema([
                    Select::make('review_id')
                        ->label(__('Review'))
                        ->options(fn (): array => Review::query()
                            ->where('tenant_id', Filament::getTenant()->id)
                            ->whereIn('location_id', LocationScopedDashboardResource::locationIds())
                            ->latest('reviewed_at')
                            ->limit(100)
                            ->get()
                            ->mapWithKeys(fn (Review $review): array => [
                                $review->id => "{$review->rating}/5 - ".str((string) $review->review_text)->limit(70),
                            ])
                            ->toArray())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data, ReviewReportabilityService $service): void {
                    $review = Review::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereIn('location_id', LocationScopedDashboardResource::locationIds())
                        ->findOrFail($data['review_id']);

                    $service->analyzeReview($review, true);

                    Notification::make()
                        ->success()
                        ->title(__('Reportability checked.'))
                        ->send();
                }),
        ];
    }

    public function getTabs(): array
    {
        return [
            'best_candidates' => Tab::make(__('Best candidates'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [
                    ReviewReportabilityStatus::LIKELY_REPORTABLE,
                    ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ])),
            'longshots' => Tab::make(__('Longshots'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where(function ($q) {
                    $q->whereIn('status', [
                        ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
                        ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
                    ]);
                })),
            'possible' => Tab::make(__('Possible'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW)),
            'unlikely' => Tab::make(__('Unlikely'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [
                    ReviewReportabilityStatus::NOT_REPORTABLE,
                    ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
                    ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
                    ReviewReportabilityStatus::NOT_CHECKED,
                ])),
            'insufficient_evidence' => Tab::make(__('Insufficient evidence'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE)),
            'reported_manually' => Tab::make(__('Reported manually'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('manually_reported_at')),
            'resolved_dismissed' => Tab::make(__('Resolved / dismissed'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('report_status', [
                    ReviewReportStatus::REMOVED,
                    ReviewReportStatus::NO_ACTION,
                ])),
            'all' => Tab::make(__('All')),
        ];
    }
}
