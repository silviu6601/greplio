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
use Illuminate\Database\Eloquent\Builder;

class ListReviewReportabilityAnalyses extends ListRecords
{
    protected static string $resource = ReviewReportabilityAnalysisResource::class;

    public function getSubheading(): ?string
    {
        $snapshot = app(GooglePolicyValidationService::class)->currentSnapshot();
        $threshold = app(AiReplySettingsResolver::class)->resolve(Filament::getTenant())->requireApprovalForRatingLte ?? 3;
        $policy = $snapshot['policy_source_status'] === 'static_fallback'
            ? __('Google policy checked: fallback category pack. Refresh policy cache to verify against latest Google guidance.')
            : __('Google policy checked: current cached policy data.');

        return __('Find reviews that may match Google’s report categories. Negative or disputed reviews are not always removable.')
            .' '.__('Google removes reviews only when they violate policy. Customer disputes, harsh opinions, or complaints about service usually require a response, not a report.')
            .' '.__('Default review queue uses your Brand Voice approval threshold: ratings at or below :threshold stars.', ['threshold' => $threshold])
            .' '.__('Showing reviews rated :threshold stars or below, plus any review with possible Google policy signals.', ['threshold' => $threshold])
            .' '.$policy;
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
            'needs_review' => Tab::make(__('Needs review'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->applyNeedsReviewScope($query)),
            'likely_reportable' => Tab::make(__('Likely reportable'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::LIKELY_REPORTABLE)),
            'possibly_reportable' => Tab::make(__('Possibly reportable'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::POSSIBLY_REPORTABLE)),
            'human_review' => Tab::make(__('Human review'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW)),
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
        $tenantId = (int) Filament::getTenant()->id;
        $categories = array_keys(GoogleReviewReportCategory::options());
        $placeholders = implode(',', array_fill(0, count($categories), '?'));

        return $query
            ->whereNull('manually_reported_at')
            ->whereNotIn('report_status', [ReviewReportStatus::REPORTED_MANUALLY, ReviewReportStatus::REMOVED, ReviewReportStatus::NO_ACTION])
            ->where(function (Builder $query) use ($tenantId, $categories, $placeholders): void {
                $query->whereRaw(
                    'rating <= COALESCE((SELECT require_approval_for_rating_lte FROM ai_reply_settings WHERE tenant_id = ? AND location_id = review_reportability_analyses.location_id LIMIT 1), (SELECT require_approval_for_rating_lte FROM ai_reply_settings WHERE tenant_id = ? AND location_id IS NULL LIMIT 1), 3)',
                    [$tenantId, $tenantId],
                )
                    ->orWhereRaw("recommended_policy_category IN ({$placeholders})", $categories)
                    ->orWhere('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW);
            });
    }
}
