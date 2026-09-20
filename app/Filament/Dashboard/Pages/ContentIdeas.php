<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ContentIdea;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Step 29A — Content Ideas: what to post next.
 *
 * One small, useful set of content opportunities per location, already decided
 * by Greplio's Content Strategist and grounded in real business signals. The
 * page only reads stored ideas and never calls a provider; Google Posts stays
 * the draft/review/publish workflow.
 */
class ContentIdeas extends Page implements HasTable
{
    use HasPageHelp;
    use HasTabs;
    use InteractsWithTable;

    protected string $pageHelpKey = 'content_ideas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'Growth';

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('Content Ideas');
    }

    public function getTitle(): string
    {
        return __('What to post next');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Greplio finds useful topics from your business, customers, and local context and prepares the next post for you.'));
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return ContentIdea::STATUS_POST_NEXT;
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.dashboard.content-ideas.preparing-notice')
                ->viewData(fn (): array => ['locations' => $this->locationsWithoutIdeas()])
                ->visible(fn (): bool => $this->locationsWithoutIdeas() !== []),
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    /**
     * Locations where Greplio has not produced an idea yet. Read-only.
     *
     * @return array<int, string>
     */
    public function locationsWithoutIdeas(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        $scoped = LocationScopedDashboardResource::locationOptions();

        $withIdeas = ContentIdea::query()
            ->where('tenant_id', $tenant->id)
            ->active()
            ->pluck('location_id')
            ->unique()
            ->all();

        return array_values(array_diff_key($scoped, array_flip(array_map('intval', $withIdeas))));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                if (Filament::getTenant() === null) {
                    return ContentIdea::query()->whereRaw('1 = 0');
                }

                return LocationScopedDashboardResource::scope(ContentIdea::query());
            })
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->modifyQueryWithActiveTab($query))
            ->columns([
                TextColumn::make('location_name')
                    ->label(__('Location'))
                    ->weight('semibold')
                    ->state(fn (ContentIdea $record): string => (string) ($record->location?->name ?? ''))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('location', fn (Builder $locationQuery): Builder => $locationQuery->where('name', 'like', '%'.$search.'%')))
                    ->extraCellAttributes(['class' => 'min-w-[9rem] align-top']),
                TextColumn::make('title')
                    ->label(__('What to post'))
                    ->wrap()
                    ->weight(fn (ContentIdea $record): string => $record->isPostNext() ? 'semibold' : 'normal')
                    ->searchable()
                    ->description(fn (ContentIdea $record): ?string => $record->isPostNext() ? __('Post next') : null)
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[13rem]']),
                TextColumn::make('why_now')
                    ->label(__('Why this idea'))
                    ->wrap()
                    ->lineClamp(3)
                    ->searchable()
                    ->visibleFrom('md')
                    ->extraCellAttributes(['class' => 'min-w-0 align-top lg:min-w-[16rem]']),
                TextColumn::make('ready')
                    ->label(__('Ready'))
                    ->badge()
                    ->state(fn (ContentIdea $record): string => $record->hasPreparedPost() ? __('Draft ready') : __('Idea ready'))
                    ->color(fn (ContentIdea $record): string => $record->hasPreparedPost() ? 'success' : 'gray')
                    ->visibleFrom('sm')
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('action')
                    ->label(__('Action'))
                    ->badge()
                    ->color(fn (ContentIdea $record): string => $record->hasPreparedPost() ? 'info' : 'success')
                    ->state(fn (ContentIdea $record): string => $record->hasPreparedPost() ? __('Review draft') : __('Prepare post'))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
            ])
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
            ])
            ->recordAction('reviewIdea')
            ->recordActions([
                self::reviewIdeaAction(),
                self::draftAction(),
                ActionGroup::make([
                    self::useLaterAction(),
                    self::dismissAction(),
                    self::reopenAction(),
                ])
                    ->label(__('More'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment('end')
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("case status when 'post_next' then 0 when 'good_idea' then 1 when 'used' then 2 else 3 end")
                ->orderByDesc('updated_at'))
            ->emptyStateHeading(fn (): string => $this->activeTab === ContentIdea::STATUS_POST_NEXT
                ? __('No strong new idea right now')
                : __('Nothing to post yet'))
            ->emptyStateDescription(fn (): string => $this->activeTab === ContentIdea::STATUS_POST_NEXT
                ? __('Greplio will keep looking. It only suggests something when it is genuinely worth posting for this location.')
                : __('Greplio lists a topic here when it finds something genuinely worth posting for this location.'));
    }

    /**
     * The four simple tabs. Counts come from the same scoped query the table
     * uses, so a tab can never disagree with the rows it shows.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = self::tabCounts();

        return [
            ContentIdea::STATUS_POST_NEXT => Tab::make(__('Post next'))
                ->badge($counts[ContentIdea::STATUS_POST_NEXT])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, ContentIdea::STATUS_POST_NEXT)),
            'more_ideas' => Tab::make(__('More ideas'))
                ->badge($counts['more_ideas'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, 'more_ideas')),
            ContentIdea::STATUS_USED => Tab::make(__('Used'))
                ->badge($counts[ContentIdea::STATUS_USED])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, ContentIdea::STATUS_USED)),
            ContentIdea::STATUS_DISMISSED => Tab::make(__('Dismissed'))
                ->badge($counts[ContentIdea::STATUS_DISMISSED])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, ContentIdea::STATUS_DISMISSED)),
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function tabCounts(): array
    {
        $base = fn (): Builder => LocationScopedDashboardResource::scope(ContentIdea::query());

        return [
            ContentIdea::STATUS_POST_NEXT => self::scopeStatus($base(), ContentIdea::STATUS_POST_NEXT)->count(),
            'more_ideas' => self::scopeStatus($base(), 'more_ideas')->count(),
            ContentIdea::STATUS_USED => self::scopeStatus($base(), ContentIdea::STATUS_USED)->count(),
            ContentIdea::STATUS_DISMISSED => self::scopeStatus($base(), ContentIdea::STATUS_DISMISSED)->count(),
        ];
    }

    /**
     * @param  Builder<ContentIdea>  $query
     * @return Builder<ContentIdea>
     */
    public static function scopeStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'more_ideas' => $query->where('status', ContentIdea::STATUS_GOOD_IDEA),
            ContentIdea::STATUS_USED => $query->where('status', ContentIdea::STATUS_USED),
            ContentIdea::STATUS_DISMISSED => $query->where('status', ContentIdea::STATUS_DISMISSED),
            default => $query->where('status', ContentIdea::STATUS_POST_NEXT),
        };
    }

    /**
     * The right slide-over: what to post, why it is worth posting, what the post
     * should cover, the visual and the plain-language evidence. No technical AI
     * metadata.
     */
    public static function reviewIdeaAction(string $name = 'reviewIdea'): Action
    {
        return Action::make($name)
            ->label(__('Review idea'))
            ->icon('heroicon-o-light-bulb')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (ContentIdea $record): string => (string) $record->title)
            ->modalDescription(fn (ContentIdea $record): string => (string) $record->why_now)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (ContentIdea $record): array => self::drawerSections($record))
            ->extraModalFooterActions(fn (ContentIdea $record): array => array_values(array_filter([
                self::draftAction('drawerDraft'),
                $record->status === ContentIdea::STATUS_POST_NEXT ? self::useLaterAction() : null,
                in_array($record->status, ContentIdea::ACTIVE_STATUSES, true) ? self::dismissAction() : null,
                $record->status === ContentIdea::STATUS_DISMISSED ? self::reopenAction() : null,
            ])));
    }

    /**
     * The primary handoff: the existing, safe Google post creation workflow.
     */
    public static function draftAction(string $name = 'draft'): Action
    {
        return Action::make($name)
            ->label(fn (ContentIdea $record): string => $record->hasPreparedPost() ? __('Review draft') : __('Prepare post'))
            ->icon(fn (ContentIdea $record): string => $record->hasPreparedPost() ? 'heroicon-o-document-check' : 'heroicon-o-paper-airplane')
            ->color(fn (ContentIdea $record): string => $record->hasPreparedPost() ? 'info' : 'success')
            ->link()
            ->url(fn (ContentIdea $record): ?string => self::draftUrl($record));
    }

    public static function useLaterAction(string $name = 'useLater'): Action
    {
        return Action::make($name)
            ->label(__('Use later'))
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->visible(fn (ContentIdea $record): bool => $record->status === ContentIdea::STATUS_POST_NEXT)
            ->action(function (ContentIdea $record): void {
                self::useLater($record);
            });
    }

    public static function dismissAction(string $name = 'dismiss'): Action
    {
        return Action::make($name)
            ->label(__('Dismiss'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->visible(fn (ContentIdea $record): bool => in_array($record->status, ContentIdea::ACTIVE_STATUSES, true))
            ->modalHeading(__('Dismiss this idea?'))
            ->modalDescription(__('Greplio stops proposing this topic. You can bring it back from the Dismissed tab.'))
            ->modalSubmitActionLabel(__('Dismiss idea'))
            ->schema([
                Select::make('reason')
                    ->label(__('Why? (optional)'))
                    ->options([
                        'not_relevant' => __('Not relevant'),
                        'already_covered' => __('Already covered'),
                        'not_right_now' => __('Not right now'),
                        'other' => __('Other'),
                    ])
                    ->placeholder(__('No reason needed'))
                    ->native(false),
            ])
            ->action(function (ContentIdea $record, array $data): void {
                self::dismiss($record, is_string($data['reason'] ?? null) ? $data['reason'] : null);
            });
    }

    public static function reopenAction(string $name = 'reopen'): Action
    {
        return Action::make($name)
            ->label(__('Bring back'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (ContentIdea $record): bool => $record->status === ContentIdea::STATUS_DISMISSED)
            ->action(function (ContentIdea $record): void {
                self::reopen($record);
            });
    }

    public static function draftUrl(ContentIdea $idea): ?string
    {
        if ($idea->hasPreparedPost()) {
            return GooglePostResource::getUrl('edit', ['record' => (int) $idea->prepared_as_post_id]);
        }

        return GooglePostResource::getUrl('create').'?content_idea_id='.(int) $idea->getKey();
    }

    private static function useLater(ContentIdea $idea): void
    {
        if ($idea->status !== ContentIdea::STATUS_POST_NEXT) {
            return;
        }

        $idea->forceFill(['status' => ContentIdea::STATUS_GOOD_IDEA])->save();

        /*
         * Keep exactly one "post next" when another good idea exists, so the
         * page always answers "what should I post next?".
         */
        app(ContentOpportunityMaterializer::class)->promoteNextIdea($idea);
    }

    private static function dismiss(ContentIdea $idea, ?string $reason = null): void
    {
        $reason = filled($reason) ? $reason : 'customer_dismissed';

        $idea->forceFill([
            'status' => ContentIdea::STATUS_DISMISSED,
            'dismissed_at' => now(),
            'dismissed_by' => auth()->id(),
            'dismissed_reason' => $reason,
        ])->save();

        /*
         * A dismissed "Post next" must not leave the location without a
         * suggestion: promote the next good idea that is already there.
         */
        app(ContentOpportunityMaterializer::class)->promoteNextIdea($idea);
    }

    private static function reopen(ContentIdea $idea): void
    {
        $idea->forceFill([
            'status' => ContentIdea::STATUS_GOOD_IDEA,
            'dismissed_at' => null,
            'dismissed_by' => null,
            'dismissed_reason' => null,
            'used_at' => null,
            'prepared_as_post_id' => null,
        ])->save();

        app(ContentOpportunityMaterializer::class)->promoteNextIdea($idea);
    }

    /**
     * @return array<int, Section>
     */
    private static function drawerSections(ContentIdea $idea): array
    {
        $points = array_values(array_filter((array) ($idea->key_points ?? []), 'is_string'));
        $evidence = array_values(array_filter((array) ($idea->evidence_basis ?? []), 'is_array'));

        return [
            Section::make(__('What to post'))
                ->schema([
                    Placeholder::make('idea_location')->label(__('Location'))->content((string) ($idea->location?->name ?? '')),
                    Placeholder::make('idea_freshness')->label(__('Good to post'))->content($idea->freshnessLabel()),
                    Placeholder::make('idea_title')->label('')->content((string) $idea->title)->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Why this idea'))
                ->schema([
                    Placeholder::make('idea_why')->label('')->content((string) $idea->why_now)->columnSpanFull(),
                ]),
            Section::make(__('What the post should cover'))
                ->schema([
                    Placeholder::make('idea_angle')->label('')->content((string) $idea->content_angle)->columnSpanFull(),
                    Placeholder::make('idea_points')
                        ->label('')
                        ->visible($points !== [])
                        ->content(new HtmlString(
                            '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
                            .implode('', array_map(fn (string $point): string => '<li>'.e($point).'</li>', $points))
                            .'</ul>',
                        ))
                        ->columnSpanFull(),
                ]),
            Section::make(__('Suggested visual'))
                ->schema([
                    Placeholder::make('idea_visual')
                        ->label('')
                        ->content(app(ContentIdeaVisualGuidanceService::class)->resolve($idea)->customerText)
                        ->columnSpanFull(),
                ])
                ->visible(filled($idea->suggested_visual)),
            Section::make(__('Based on'))
                ->schema([
                    Placeholder::make('idea_evidence')
                        ->label('')
                        ->content(fn (): HtmlString => new HtmlString(self::evidenceList($evidence)))
                        ->columnSpanFull(),
                ]),
            Section::make(__('Ready'))
                ->schema([
                    Placeholder::make('idea_ready')
                        ->label('')
                        ->content($idea->hasPreparedPost()
                            ? __('Draft ready — the post is waiting in Google Posts for your review.')
                            : __('Idea ready — Greplio can prepare the post for you.'))
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     */
    private static function evidenceList(array $evidence): string
    {
        $items = [];

        foreach ($evidence as $entry) {
            $label = trim((string) ($entry['label'] ?? ''));

            if ($label === '') {
                continue;
            }

            $detail = trim((string) ($entry['detail'] ?? ''));

            $items[] = '<li>'.e($label).($detail !== '' ? ' — '.e($detail) : '').'</li>';
        }

        if ($items === []) {
            return '<p class="text-sm text-gray-500">'.e(__('Greplio is refreshing the basis for this idea.')).'</p>';
        }

        return '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'.implode('', $items).'</ul>';
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return app(ContentOpportunityPoolService::class)->enabled();
    }
}
