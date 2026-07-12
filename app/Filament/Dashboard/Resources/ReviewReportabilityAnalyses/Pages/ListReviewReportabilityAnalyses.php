<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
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

class ListReviewReportabilityAnalyses extends ListRecords
{
    protected static string $resource = ReviewReportabilityAnalysisResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $snapshot = app(GooglePolicyValidationService::class)->currentSnapshot();
        $threshold = app(AiReplySettingsResolver::class)->resolve(Filament::getTenant())->requireApprovalForRatingLte ?? 3;

        return view('filament.dashboard.review-reportability.header', [
            'threshold' => $threshold,
            'usesFallbackPolicyPack' => $snapshot['policy_source_status'] === 'static_fallback',
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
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
            'report_candidates' => Tab::make(__('Report candidates'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [
                    ReviewReportabilityStatus::LIKELY_REPORTABLE,
                    ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ])),
            'needs_review' => Tab::make(__('Needs review'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->applyNeedsReviewScope($query)),
            'likely_reportable' => Tab::make(__('Report now'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::LIKELY_REPORTABLE)),
            'possibly_reportable' => Tab::make(__('Inspect before reporting'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::POSSIBLY_REPORTABLE)),
            'human_review' => Tab::make(__('Inspect'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW)
                    ->whereIn('recommended_policy_category', array_keys(GoogleReviewReportCategory::options()))),
            'not_reportable' => Tab::make(__('Not reportable'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::UNLIKELY_REPORTABLE])),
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

    private function applyNeedsReviewScope(Builder $query): Builder
    {
        return $query
            ->whereNull('manually_reported_at')
            ->whereNotIn('report_status', [ReviewReportStatus::REPORTED_MANUALLY, ReviewReportStatus::REMOVED, ReviewReportStatus::NO_ACTION])
            ->whereIn('status', [
                ReviewReportabilityStatus::NOT_CHECKED,
                ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            ]);
    }
}
