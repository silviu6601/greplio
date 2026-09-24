<?php

namespace App\Filament\Dashboard\Resources\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\CustomerIssues\Pages\ListCustomerIssues;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\CustomerIssue;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\CustomerIssues\CustomerIssuePatternText;
use App\Services\Greplio\CustomerIssues\CustomerIssueWorkflowService;
use App\Services\TenantPermissionService;
use App\Support\Greplio\CustomerIssues\CustomerIssueLabel;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Step 26B — Customer Issues: the customer-facing Customer Recovery & Business
 * Issues manager that replaces the rule-heavy Risk Alerts experience.
 *
 * The table is deliberately plain: what the customer said, what Greplio found,
 * whether it is happening repeatedly, what to do next, how urgent it is, and one
 * action. Classification comes from the canonical CustomerIssueIntelligence
 * analyses; the row itself only stores the human workflow state.
 */
class CustomerIssueResource extends Resource
{
    protected static ?string $model = CustomerIssue::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'customer-issues-records';

    /** Step 38A — the Team/Reputation destination is the problem board page. */
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make()
                    /*
                     * Tablet widths (md–lg) keep the customer feedback, what
                     * Greplio found, the pattern and the one action. "What to do"
                     * compresses away there because the slide-over always shows
                     * the full recommendation, so a tablet never side-scrolls.
                     */
                    ->extraCellAttributes(['class' => 'min-w-[7rem] align-top']),
                TextColumn::make('customer_feedback')
                    ->label(__('Customer feedback'))
                    ->state(fn (CustomerIssue $record): string => self::feedbackPlainText($record))
                    ->formatStateUsing(fn (string $state, CustomerIssue $record): HtmlString => self::feedbackCellHtml($record))
                    ->tooltip(fn (CustomerIssue $record): string => self::feedbackPlainText($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyReviewSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[10rem] lg:min-w-[13rem]']),
                TextColumn::make('greplio_found')
                    ->label(__('Greplio found'))
                    ->state(fn (CustomerIssue $record): string => self::issueLabel($record))
                    ->formatStateUsing(fn (string $state, CustomerIssue $record): HtmlString => self::foundCellHtml($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyFoundSearch($query, $search))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[9rem] lg:min-w-[11rem]']),
                TextColumn::make('pattern')
                    ->label(__('Pattern'))
                    ->state(fn (CustomerIssue $record): ?string => self::patternText($record))
                    ->placeholder('—')
                    ->wrap()
                    ->extraHeaderAttributes(['class' => 'md:hidden lg:table-cell'])
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:hidden lg:table-cell lg:min-w-[9rem]']),
                TextColumn::make('what_to_do')
                    ->label(__('What to do'))
                    ->state(fn (CustomerIssue $record): string => self::recommendation($record))
                    ->tooltip(fn (CustomerIssue $record): string => self::recommendation($record))
                    ->wrap()
                    ->lineClamp(3)
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyRecommendationSearch($query, $search))
                    ->extraHeaderAttributes(['class' => 'md:hidden lg:table-cell'])
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:hidden lg:table-cell lg:min-w-[11rem]']),
                TextColumn::make('priority')
                    ->label(__('Priority'))
                    ->state(fn (CustomerIssue $record): string => (string) ($record->analysis?->priority ?? CustomerIssuePriority::MONITOR))
                    ->formatStateUsing(fn (string $state): string => CustomerIssuePriority::label($state))
                    ->badge()
                    ->color(fn (string $state): string => self::priorityColor($state))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->formatStateUsing(fn (string $state): string => CustomerIssueStatus::label($state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        CustomerIssueStatus::RESOLVED => 'success',
                        CustomerIssueStatus::DISMISSED => 'gray',
                        CustomerIssueStatus::WATCHING => 'info',
                        default => 'warning',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
            ])
            ->recordAction('reviewIssue')
            ->recordActions([
                self::reviewIssueAction(),
                ActionGroup::make([
                    self::markResolvedAction(),
                    self::replyHandoffAction(),
                    self::openReviewAction(),
                    self::watchAction(),
                    self::dismissAction(),
                    self::reopenAction(),
                    self::checkReportabilityAction(),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment('end')
            ->emptyStateHeading(__('No customer issues found'))
            ->emptyStateDescription(__('Greplio surfaces a review here only when it reveals something a manager should act on. Positive and rating-only reviews stay in Reviews.'))
            ->defaultSort('id', 'desc');
    }

    /**
     * One status workflow for Customer Issues. Every tab is defined from the
     * persisted workflow status — never by a second overlapping filter and never
     * by provider, model, confidence or rule metadata.
     *
     * @return array<string, Tab>
     */
    public static function tabs(): array
    {
        $counts = self::tabCounts();

        return [
            'needs_attention' => Tab::make(__('Needs attention'))
                ->badge($counts['needs_attention'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'needs_attention')),
            'watching' => Tab::make(__('Watching'))
                ->badge($counts['watching'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'watching')),
            'resolved' => Tab::make(__('Resolved'))
                ->badge($counts['resolved'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'resolved')),
            'all' => Tab::make(__('All issues'))
                ->badge($counts['all'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatusTab($query, 'all')),
        ];
    }

    public static function scopeStatusTab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'needs_attention' => $query->where('customer_issues.status', CustomerIssueStatus::NEEDS_ATTENTION),
            'watching' => $query->where('customer_issues.status', CustomerIssueStatus::WATCHING),
            'resolved' => $query->where('customer_issues.status', CustomerIssueStatus::RESOLVED),
            /*
             * "All issues" is every tracked issue a manager has not explicitly
             * set aside. Dismissed rows keep their history without polluting the
             * working list.
             */
            default => $query->where('customer_issues.status', '!=', CustomerIssueStatus::DISMISSED),
        };
    }

    /**
     * @return array{needs_attention: int, watching: int, resolved: int, all: int, dismissed: int}
     */
    public static function tabCounts(): array
    {
        $base = fn (): Builder => static::getEloquentQuery();

        return [
            'needs_attention' => self::scopeStatusTab($base(), 'needs_attention')->count(),
            'watching' => self::scopeStatusTab($base(), 'watching')->count(),
            'resolved' => self::scopeStatusTab($base(), 'resolved')->count(),
            'all' => self::scopeStatusTab($base(), 'all')->count(),
            'dismissed' => CustomerIssue::query()
                ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
                ->where('status', CustomerIssueStatus::DISMISSED)
                ->count(),
        ];
    }

    public static function reviewIssueAction(string $name = 'reviewIssue'): Action
    {
        return Action::make($name)
            ->label(__('Review issue'))
            ->icon('heroicon-o-lifebuoy')
            ->tooltip(__('See what Greplio found, what to do next, and how often it is happening.'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (CustomerIssue $record): string => __('Customer issue · :location', [
                'location' => (string) ($record->location?->name ?: __('Unknown location')),
            ]))
            ->modalDescription(fn (CustomerIssue $record): string => self::issueLabel($record))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (Action $action): array => [
                self::markResolvedAction('markResolvedFromIssue'),
                self::reopenAction('reopenFromIssue'),
                self::replyHandoffAction('replyFromIssue'),
                ActionGroup::make([
                    self::openReviewAction('openReviewFromIssue'),
                    self::watchAction('watchFromIssue'),
                    self::dismissAction('dismissFromIssue'),
                    self::checkReportabilityAction('checkReportabilityFromIssue'),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->schema(self::issueSchema());
    }

    public static function markResolvedAction(string $name = 'markResolved'): Action
    {
        return Action::make($name)
            ->label(__('Mark resolved'))
            ->icon('heroicon-o-check-circle')
            ->color('primary')
            ->button()
            ->visible(fn (CustomerIssue $record): bool => self::canManageIssues()
                && $record->status !== CustomerIssueStatus::RESOLVED)
            ->action(function (CustomerIssue $record, CustomerIssueWorkflowService $workflow): void {
                $workflow->resolve($record, auth()->user());

                Notification::make()
                    ->title(__('Issue marked as resolved.'))
                    ->body(__('Greplio kept the review and the analysis for your history.'))
                    ->success()
                    ->send();
            });
    }

    public static function reopenAction(string $name = 'reopenIssue'): Action
    {
        return Action::make($name)
            ->label(__('Reopen'))
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (CustomerIssue $record): bool => self::canManageIssues()
                && in_array($record->status, [CustomerIssueStatus::RESOLVED, CustomerIssueStatus::DISMISSED], true))
            ->action(function (CustomerIssue $record, CustomerIssueWorkflowService $workflow): void {
                $workflow->reopen($record, auth()->user());

                Notification::make()
                    ->title(__('Issue reopened.'))
                    ->success()
                    ->send();
            });
    }

    public static function watchAction(string $name = 'watchIssue'): Action
    {
        return Action::make($name)
            ->label(__('Move to watching'))
            ->icon('heroicon-o-eye')
            ->visible(fn (CustomerIssue $record): bool => self::canManageIssues()
                && $record->status === CustomerIssueStatus::NEEDS_ATTENTION)
            ->action(function (CustomerIssue $record, CustomerIssueWorkflowService $workflow): void {
                $workflow->watch($record, auth()->user());

                Notification::make()
                    ->title(__('Issue moved to watching.'))
                    ->success()
                    ->send();
            });
    }

    public static function dismissAction(string $name = 'dismissIssue'): Action
    {
        return Action::make($name)
            ->label(__('Dismiss'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('Dismiss this issue?'))
            ->modalDescription(__('It leaves your Customer Issues list. The review, the analysis and the history stay in Greplio.'))
            ->visible(fn (CustomerIssue $record): bool => self::canManageIssues()
                && $record->status !== CustomerIssueStatus::DISMISSED)
            ->action(function (CustomerIssue $record, CustomerIssueWorkflowService $workflow): void {
                $workflow->dismiss($record, auth()->user());

                Notification::make()
                    ->title(__('Issue dismissed.'))
                    ->success()
                    ->send();
            });
    }

    /**
     * One source of truth for replies: Customer Issues hands off to the normal
     * Reviews workflow instead of editing or generating replies here.
     */
    public static function replyHandoffAction(string $name = 'replyHandoff'): Action
    {
        return Action::make($name)
            ->label(fn (CustomerIssue $record): string => self::hasSuggestedReply($record)
                ? __('Review reply')
                : __('Generate reply'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('gray')
            ->button()
            ->url(fn (CustomerIssue $record): string => self::reviewReplyHandoffUrl($record));
    }

    public static function openReviewAction(string $name = 'openReview'): Action
    {
        return Action::make($name)
            ->label(__('Open review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (CustomerIssue $record): string => self::reviewReplyHandoffUrl($record));
    }

    /**
     * Policy stays secondary: the hand-off appears only when the stored analysis
     * actually flagged a credible policy question, and it never changes a
     * Reportable Reviews decision.
     */
    public static function checkReportabilityAction(string $name = 'checkReportability'): Action
    {
        return Action::make($name)
            ->label(__('Check reportability'))
            ->icon('heroicon-o-flag')
            ->color('warning')
            ->visible(fn (CustomerIssue $record): bool => self::policyReviewNeeded($record))
            ->url(fn (): string => ReviewReportabilityAnalysisResource::getUrl('index'));
    }

    /**
     * The slide-over keeps the shape a manager already knows from Reviews:
     * customer feedback → what Greplio noticed → what to do next → pattern →
     * customer recovery. Empty sections are hidden, never rendered blank.
     *
     * @return array<int, Section>
     */
    private static function issueSchema(): array
    {
        return [
            Section::make(__('Customer feedback'))
                ->schema([
                    Placeholder::make('issue_reviewer')
                        ->label(__('Reviewer'))
                        ->content(fn (CustomerIssue $record): string => self::reviewerLabel($record)),
                    Placeholder::make('issue_rating')
                        ->label(__('Rating'))
                        ->content(fn (CustomerIssue $record): HtmlString => self::ratingHtml($record)),
                    Placeholder::make('issue_location')
                        ->label(__('Location'))
                        ->content(fn (CustomerIssue $record): string => (string) ($record->location?->name ?: __('Unknown location'))),
                    Placeholder::make('issue_received')
                        ->label(__('Received'))
                        ->content(fn (CustomerIssue $record): string => self::receivedLabel($record)),
                    Placeholder::make('issue_review_text')
                        ->label(__('Full review'))
                        ->content(fn (CustomerIssue $record): string => self::feedbackPlainText($record))
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('What Greplio noticed'))
                ->schema([
                    Placeholder::make('issue_label')
                        ->label(__('Issue'))
                        ->content(fn (CustomerIssue $record): string => self::issueLabel($record)),
                    Placeholder::make('issue_what_happened')
                        ->label(__('Explanation'))
                        ->content(fn (CustomerIssue $record): string => self::whatHappened($record))
                        ->columnSpanFull(),
                ])
                ->columns(1),
            Section::make(__('What to do next'))
                ->schema(self::whatToDoSchema())
                ->columns(1),
            Section::make(__('Pattern'))
                ->visible(fn (CustomerIssue $record): bool => self::patternText($record) !== null)
                ->schema([
                    Placeholder::make('issue_pattern')
                        ->label('')
                        ->content(fn (CustomerIssue $record): string => (string) self::patternText($record)),
                ])
                ->columns(1),
            Section::make(__('Customer recovery'))
                ->schema([
                    Placeholder::make('issue_reply_status')
                        ->label(__('Suggested reply'))
                        ->content(fn (CustomerIssue $record): string => self::hasSuggestedReply($record)
                            ? __('A suggested reply is ready to review in Reviews.')
                            : __('No suggested reply yet.'))
                        ->columnSpanFull(),
                ])
                ->columns(1),
            Section::make(__('Google policy'))
                ->visible(fn (CustomerIssue $record): bool => self::policyReviewNeeded($record))
                ->schema([
                    Placeholder::make('issue_policy')
                        ->label(__('May violate Google policy'))
                        ->content(fn (CustomerIssue $record): string => self::policyReason($record))
                        ->columnSpanFull(),
                ])
                ->columns(1),
        ];
    }

    /**
     * The recommendation is always the practical next step; 0–3 things to check
     * appear only when the stored analysis actually listed them.
     *
     * @return array<int, Placeholder>
     */
    private static function whatToDoSchema(): array
    {
        $schema = [
            Placeholder::make('issue_next_step')
                ->label(__('Recommended next step'))
                ->content(fn (CustomerIssue $record): string => self::recommendation($record))
                ->columnSpanFull(),
        ];

        foreach ([0, 1, 2] as $index) {
            $schema[] = Placeholder::make('issue_check_'.$index)
                ->label(__('Check'))
                ->visible(fn (CustomerIssue $record): bool => count(self::thingsToCheck($record)) > $index)
                ->content(fn (CustomerIssue $record): string => self::thingsToCheck($record)[$index] ?? '')
                ->columnSpanFull();
        }

        return $schema;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomerIssues::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review', 'analysis'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            /*
             * Step 26B.2 — the row's analysis must BE the review's newest valid
             * analysis and must describe a real issue. Anything superseded,
             * failed or re-classified as "no specific issue" disappears from
             * Customer Issues automatically, so a calibration run cannot leave a
             * stale classification on screen and older prompt versions never
             * compete with the newest one.
             */
            ->whereHas('analysis', fn (Builder $query): Builder => $query
                ->where('contract_valid', true)
                ->where('primary_issue_code', '!=', CustomerIssueCode::NO_SPECIFIC_ISSUE))
            ->whereRaw(
                'customer_issues.analysis_id = (select max(src.id) from customer_issue_analyses src'
                .' where src.review_id = customer_issues.review_id and src.contract_valid = 1)',
            );
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        /*
         * Step 38A — Customer Issues navigation now points at the business
         * problem board page. This review-level resource stays reachable for
         * history (see CustomerIssues::allRecordsUrl()) but must not own the
         * navigation item: Filament keys navigation items by label, so an
         * identically labelled resource would win over the board page.
         */
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Customer Issues');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Customer Issues');
    }

    public static function getModelLabel(): string
    {
        return __('Customer issue');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Reputation');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::tabCounts()['needs_attention'];

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function customerIssuesEnabled(): bool
    {
        return (bool) config('services.greplio.customer_issues.enabled', true);
    }

    public static function canViewAny(): bool
    {
        return self::hasPermission(TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS);
    }

    public static function canManageIssues(): bool
    {
        return self::hasPermission(TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    private static function hasPermission(string $permission): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $permissions */
        $permissions = app(TenantPermissionService::class);

        return $permissions->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), $permission);
    }

    public static function reviewReplyHandoffUrl(CustomerIssue $record): string
    {
        return ReviewResource::getUrl('index', [
            'tableAction' => 'readAndReply',
            'tableActionRecord' => $record->review_id,
        ]);
    }

    public static function hasSuggestedReply(CustomerIssue $record): bool
    {
        return self::suggestedReply($record) !== null;
    }

    private static function suggestedReply(CustomerIssue $record): ?ReviewReplyDraft
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('review_id', $record->review_id)
            ->whereNotNull('draft_text')
            ->where('draft_text', '!=', '')
            ->orderByDesc('id')
            ->first();
    }

    public static function issueLabel(CustomerIssue $record): string
    {
        return CustomerIssueLabel::for($record->analysis?->primary_issue_code);
    }

    public static function whatHappened(CustomerIssue $record): string
    {
        $text = trim((string) ($record->analysis?->what_happened ?? ''));

        return $text !== '' ? $text : __('Greplio found a customer issue in this review.');
    }

    public static function recommendation(CustomerIssue $record): string
    {
        $text = trim((string) ($record->analysis?->recommended_next_step ?? ''));

        return $text !== '' ? $text : __('Reply to the customer and check what happened before promising a fix.');
    }

    public static function patternText(CustomerIssue $record): ?string
    {
        $analysis = $record->analysis;

        if ($analysis === null) {
            return null;
        }

        /** @var array<string, mixed> $recurrence */
        $recurrence = is_array($analysis->recurrence) ? $analysis->recurrence : [];

        return app(CustomerIssuePatternText::class)->forRecurrence(
            $recurrence,
            (string) $analysis->primary_issue_code,
            (bool) $analysis->sensitive,
        );
    }

    /**
     * @return array<int, string>
     */
    public static function thingsToCheck(CustomerIssue $record): array
    {
        $items = $record->analysis?->things_to_check ?? [];

        if (! is_array($items)) {
            return [];
        }

        return array_slice(array_values(array_filter(array_map(
            fn ($item): string => trim((string) $item),
            $items,
        ))), 0, 3);
    }

    public static function policyReviewNeeded(CustomerIssue $record): bool
    {
        return (bool) $record->analysis?->policy_review_needed;
    }

    private static function policyReason(CustomerIssue $record): string
    {
        $reason = trim((string) ($record->analysis?->policy_reason ?? ''));

        return $reason !== '' ? $reason : __('Greplio flagged a possible policy question for human review.');
    }

    public static function reviewerLabel(CustomerIssue $record): string
    {
        $name = $record->review?->reviewer_name;

        return filled($name) ? (string) $name : __('Customer');
    }

    public static function receivedLabel(CustomerIssue $record): string
    {
        $receivedAt = $record->review?->reviewed_at;

        if ($receivedAt instanceof \DateTimeInterface) {
            return $receivedAt->format((string) config('app.datetime_format'));
        }

        return filled($receivedAt) ? (string) $receivedAt : '—';
    }

    public static function ratingHtml(CustomerIssue $record): HtmlString
    {
        $review = $record->review;

        return $review !== null
            ? ReviewResource::ratingCellHtml($review)
            : new HtmlString('—');
    }

    private static function feedbackCellHtml(CustomerIssue $record): HtmlString
    {
        $html = '<div class="min-w-0 space-y-1">';
        $html .= self::ratingHtml($record)->toHtml();
        $html .= '<div class="line-clamp-3 min-w-0 whitespace-normal break-words text-sm text-gray-700 dark:text-gray-300">'
            .e(self::feedbackPlainText($record)).'</div>';
        $html .= '</div>';

        return new HtmlString($html);
    }

    private static function foundCellHtml(CustomerIssue $record): HtmlString
    {
        $html = '<div class="min-w-0 space-y-1">';
        $html .= '<div class="font-medium text-gray-950 dark:text-white">'.e(self::issueLabel($record)).'</div>';
        $html .= '<div class="line-clamp-2 min-w-0 whitespace-normal break-words text-sm text-gray-600 dark:text-gray-400">'
            .e(self::whatHappened($record)).'</div>';
        $html .= '</div>';

        return new HtmlString($html);
    }

    private static function feedbackPlainText(CustomerIssue $record): string
    {
        $review = $record->review;

        if ($review === null) {
            return '—';
        }

        $text = trim((string) $review->review_text);

        if ($text !== '') {
            return $text;
        }

        $rating = (int) $review->rating;

        return $rating > 0
            ? __('Rating only · :rating out of 5, no written feedback.', ['rating' => $rating])
            : __('Rating only, no written feedback.');
    }

    private static function applyReviewSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas('review', fn (Builder $review): Builder => $review
            ->where('review_text', 'like', "%{$search}%")
            ->orWhere('reviewer_name', 'like', "%{$search}%"));
    }

    private static function applyFoundSearch(Builder $query, string $search): Builder
    {
        $codes = CustomerIssueLabel::codesMatching($search);

        return $query->whereHas('analysis', function (Builder $analysis) use ($search, $codes): void {
            $analysis->where('what_happened', 'like', "%{$search}%")
                ->orWhere('primary_issue', 'like', "%{$search}%");

            if ($codes !== []) {
                $analysis->orWhereIn('primary_issue_code', $codes);
            }
        });
    }

    private static function applyRecommendationSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas('analysis', fn (Builder $analysis): Builder => $analysis
            ->where('recommended_next_step', 'like', "%{$search}%"));
    }

    private static function priorityColor(string $priority): string
    {
        return match ($priority) {
            CustomerIssuePriority::ACT_NOW => 'danger',
            CustomerIssuePriority::NEEDS_ATTENTION => 'warning',
            default => 'gray',
        };
    }
}
