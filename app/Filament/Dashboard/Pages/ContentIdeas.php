<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedState;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedStateResolver;
use App\Services\Greplio\ContentIdeas\CustomerContentIdeaService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use UnitEnum;

/**
 * Step 34C — Content Ideas answers one question per location: what, if
 * anything, is worth publishing next and why.
 *
 * The page is a small decision board with three states — Ready for you,
 * Worth preparing and Monitoring — driven entirely by the Step 34B truth
 * contract. It never calls a provider: Google Posts stays the draft, review and
 * publish workflow.
 */
class ContentIdeas extends Page implements HasActions
{
    use HasPageHelp;
    use InteractsWithActions;

    protected string $pageHelpKey = 'content_ideas';

    protected string $view = 'filament.dashboard.content-ideas.board';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'Growth';

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('Content Ideas');
    }

    public function getTitle(): string
    {
        return __('Content Ideas');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Useful things worth publishing, based on what Greplio is seeing.'));
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            self::addIdeaAction(),
        ];
    }

    /**
     * The decision board: Ready for you, Worth preparing, Monitoring.
     *
     * @return array{ready: array<int, array<string, mixed>>, worth: array<int, array<string, mixed>>, monitoring: array<int, array<string, mixed>>}
     */
    public function board(): array
    {
        $board = ['ready' => [], 'worth' => [], 'monitoring' => []];

        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return $board;
        }

        $ideas = LocationScopedDashboardResource::scope(ContentIdea::query())
            ->with('location')
            ->orderByRaw("case status when 'post_next' then 0 else 1 end")
            ->orderByDesc('updated_at')
            ->whereIn('status', ContentIdea::ACTIVE_STATUSES)
            ->get()
            ->groupBy('location_id');

        foreach (LocationScopedDashboardResource::locationOptions() as $locationId => $locationName) {
            $locationIdeas = $ideas->get((int) $locationId, collect());
            $primary = $locationIdeas->firstWhere('status', ContentIdea::STATUS_POST_NEXT) ?? $locationIdeas->first();

            if ($primary === null) {
                $board['monitoring'][] = [
                    'location_id' => (int) $locationId,
                    'location' => (string) $locationName,
                ];

                continue;
            }

            $card = $this->card($primary);
            $card['more'] = $locationIdeas
                ->reject(fn (ContentIdea $idea): bool => (int) $idea->getKey() === (int) $primary->getKey())
                ->map(fn (ContentIdea $idea): array => $this->card($idea, compact: true))
                ->values()
                ->all();
            $card['location_id'] = (int) $locationId;
            $card['location'] = (string) $locationName;

            if ($card['prepared_state'] === ContentOpportunityPreparedState::STATE_READY_FOR_YOU) {
                $board['ready'][] = $card;

                continue;
            }

            $board['worth'][] = $card;
        }

        return $board;
    }

    /**
     * Used and dismissed ideas stay reachable, without competing with the board.
     *
     * @return array<int, array<string, mixed>>
     */
    public function earlierIdeas(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        return LocationScopedDashboardResource::scope(ContentIdea::query())
            ->with('location')
            ->whereIn('status', [ContentIdea::STATUS_USED, ContentIdea::STATUS_DISMISSED])
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get()
            ->map(fn (ContentIdea $idea): array => $this->card($idea, compact: true) + [
                'status_label' => $idea->statusLabel(),
                'is_dismissed' => $idea->status === ContentIdea::STATUS_DISMISSED,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function card(ContentIdea $idea, bool $compact = false): array
    {
        $prepared = self::preparedState($idea);

        return [
            'id' => (int) $idea->getKey(),
            'title' => (string) $idea->title,
            'why_now' => (string) $idea->why_now,
            'evidence' => $this->evidenceBullets($idea),
            'freshness_label' => $idea->freshnessLabel(),
            'prepared_state' => $prepared->state,
            'prepared_badge' => $prepared->customerLabel()['badge'],
            'action_label' => $prepared->customerLabel()['action'],
            'action_url' => self::draftUrl($idea),
            'is_customer_idea' => $idea->isCustomerIdea(),
            'compact' => $compact,
            'idea_key' => (string) $idea->idea_key,
        ];
    }

    /**
     * Plain-language evidence for the customer: what Greplio noticed.
     *
     * @return array<int, string>
     */
    private function evidenceBullets(ContentIdea $idea): array
    {
        $bullets = [];

        foreach ((array) ($idea->evidence_basis ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $detail = trim((string) ($entry['detail'] ?? ''));
            $label = trim((string) ($entry['label'] ?? ''));
            $bullet = $detail !== '' ? $detail : $label;

            if ($bullet === '') {
                continue;
            }

            $bullets[] = $bullet;
        }

        return array_slice(array_values(array_unique($bullets)), 0, 3);
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return ContentIdea::STATUS_POST_NEXT;
    }

    /**
     * Step 29E — the complementary flow: "I already know what I want to post
     * about". A customer idea is created here and becomes usable through the
     * same Prepare post handoff as Greplio's own ideas.
     */
    public static function addIdeaAction(string $name = 'addIdea'): Action
    {
        return Action::make($name)
            ->label(__('+ Add idea'))
            ->icon('heroicon-o-plus')
            ->color('primary')
            ->modalHeading(__('Add your own idea'))
            ->modalDescription(__('Type the idea in your own words. Greplio prepares the post from it.'))
            ->modalSubmitActionLabel(__('Add idea'))
            ->schema(fn (): array => [
                Select::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                    ->required()
                    ->searchable()
                    ->native(false),
                TextInput::make('topic')
                    ->label(__('What do you want to post about?'))
                    ->placeholder(__("e.g. Tips for keeping children's teeth healthy during Halloween"))
                    ->required()
                    ->maxLength(160)
                    ->live(onBlur: true),
                Textarea::make('notes')
                    ->label(__('Notes'))
                    ->placeholder(__('Anything you want the post to mention? Optional.'))
                    ->rows(3)
                    ->maxLength(1000),
                Placeholder::make('duplicate_warning')
                    ->hiddenLabel()
                    ->content(fn (Get $get): string => ($similar = self::similarIdeaFor($get)) !== null
                        ? __('You already have a similar idea: :title', ['title' => (string) $similar->title])
                        : '')
                    ->visible(fn (Get $get): bool => self::similarIdeaFor($get) !== null),
                Toggle::make('add_anyway')
                    ->label(__('Add anyway'))
                    ->helperText(__('Keep your wording instead of the idea you already have.'))
                    ->visible(fn (Get $get): bool => self::similarIdeaFor($get) !== null),
            ])
            ->action(function (array $data, ?Component $livewire = null): void {
                $location = self::locationFromState($data['location_id'] ?? null);

                if ($location === null) {
                    Notification::make()
                        ->title(__('Choose a location for this idea.'))
                        ->warning()
                        ->send();

                    return;
                }

                $service = app(CustomerContentIdeaService::class);
                $topic = trim((string) ($data['topic'] ?? ''));
                $similar = $service->similarActiveIdea($location, $topic);

                if ($similar !== null && ($data['add_anyway'] ?? false) !== true) {
                    Notification::make()
                        ->title(__('You already have a similar idea.'))
                        ->body((string) $similar->title)
                        ->warning()
                        ->send();

                    return;
                }

                $service->create($location, $topic, isset($data['notes']) ? (string) $data['notes'] : null);

                Notification::make()
                    ->title(__('Idea added.'))
                    ->body(__('Use Prepare post whenever you are ready.'))
                    ->success()
                    ->send();

                if ($livewire instanceof self) {
                    $livewire->unmountAction();
                }
            });
    }

    /**
     * The reactive duplicate hint: deterministic similarity only, no paid call.
     */
    private static function similarIdeaFor(Get $get): ?ContentIdea
    {
        $topic = trim((string) ($get('topic') ?? ''));
        $location = self::locationFromState($get('location_id'));

        if ($topic === '' || $location === null) {
            return null;
        }

        return app(CustomerContentIdeaService::class)->similarActiveIdea($location, $topic);
    }

    private static function locationFromState(mixed $locationId): ?Location
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return null;
        }

        $id = (int) $locationId;

        if ($id <= 0) {
            return null;
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($id)
            ->first();
    }

    /**
     * The detail slide-over: what to post, why it is worth posting, what the
     * post should cover, the visual and the plain-language evidence.
     */
    public static function ideaDetailsAction(string $name = 'ideaDetails'): Action
    {
        return Action::make($name)
            ->label(__('Details'))
            ->icon('heroicon-o-light-bulb')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(function (array $arguments): string {
                $idea = self::ideaFromArguments($arguments);

                return $idea === null ? __('Idea details') : (string) $idea->title;
            })
            ->modalDescription(function (array $arguments): string {
                $idea = self::ideaFromArguments($arguments);

                return $idea === null ? '' : (string) $idea->why_now;
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (array $arguments): array => ($idea = self::ideaFromArguments($arguments)) === null
                ? []
                : self::drawerSections($idea))
            ->extraModalFooterActions(function (array $arguments): array {
                $idea = self::ideaFromArguments($arguments);

                if ($idea === null) {
                    return [];
                }

                return array_values(array_filter([
                    $idea->status === ContentIdea::STATUS_DISMISSED ? self::reopenIdeaAction() : null,
                    in_array($idea->status, ContentIdea::ACTIVE_STATUSES, true) ? self::dismissIdeaAction() : null,
                ]));
            });
    }

    public static function useLaterIdeaAction(string $name = 'useLaterIdea'): Action
    {
        return Action::make($name)
            ->label(__('Use later'))
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('Keep this idea for later?'))
            ->modalDescription(__('Another idea becomes your next post.'))
            ->visible(fn (array $arguments): bool => (self::ideaFromArguments($arguments)?->status) === ContentIdea::STATUS_POST_NEXT)
            ->action(function (array $arguments): void {
                $idea = self::ideaFromArguments($arguments);

                if ($idea === null) {
                    return;
                }

                self::useLater($idea);
                Notification::make()->title(__('Moved to more ideas.'))->success()->send();
            });
    }

    public static function editIdeaAction(string $name = 'editIdea'): Action
    {
        return Action::make($name)
            ->label(__('Edit idea'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->modalHeading(__('Edit your idea'))
            ->modalSubmitActionLabel(__('Save idea'))
            ->visible(fn (array $arguments): bool => self::ideaFromArguments($arguments)?->isCustomerIdea() === true)
            ->fillForm(function (array $arguments): array {
                $idea = self::ideaFromArguments($arguments);

                return [
                    'location_id' => $idea?->location_id,
                    'topic' => (string) ($idea?->title ?? ''),
                    'notes' => (string) ($idea?->customer_notes ?? ''),
                ];
            })
            ->schema([
                Select::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                    ->required()
                    ->searchable()
                    ->native(false),
                TextInput::make('topic')
                    ->label(__('What do you want to post about?'))
                    ->required()
                    ->maxLength(160),
                Textarea::make('notes')
                    ->label(__('Notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->action(function (array $arguments, array $data): void {
                $idea = self::ideaFromArguments($arguments);

                if ($idea === null) {
                    return;
                }

                app(CustomerContentIdeaService::class)->update(
                    $idea,
                    (string) ($data['topic'] ?? $idea->title),
                    isset($data['notes']) ? (string) $data['notes'] : null,
                    self::locationFromState($data['location_id'] ?? null),
                );

                Notification::make()
                    ->title(__('Idea updated.'))
                    ->success()
                    ->send();
            });
    }

    public static function dismissIdeaAction(string $name = 'dismissIdea'): Action
    {
        return Action::make($name)
            ->label(__('Not relevant'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->modalHeading(__('Dismiss this idea?'))
            ->modalDescription(__('Greplio stops proposing this topic. You can bring it back later.'))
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
            ->action(function (array $arguments, array $data): void {
                $idea = self::ideaFromArguments($arguments);

                if ($idea === null) {
                    return;
                }

                self::dismiss($idea, is_string($data['reason'] ?? null) ? $data['reason'] : null);
            });
    }

    public static function reopenIdeaAction(string $name = 'reopenIdea'): Action
    {
        return Action::make($name)
            ->label(__('Bring back'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->action(function (array $arguments): void {
                $idea = self::ideaFromArguments($arguments);

                if ($idea === null) {
                    return;
                }

                self::reopen($idea);
                Notification::make()->title(__('Idea brought back.'))->success()->send();
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function ideaFromArguments(array $arguments): ?ContentIdea
    {
        $ideaId = (int) ($arguments['idea'] ?? 0);
        $tenant = Filament::getTenant();

        if ($ideaId <= 0 || ! $tenant instanceof Tenant) {
            return null;
        }

        /** @var ContentIdea|null $idea */
        $idea = LocationScopedDashboardResource::scope(ContentIdea::query())
            ->with('location')
            ->whereKey($ideaId)
            ->first();

        return $idea;
    }

    public static function draftUrl(ContentIdea $idea): ?string
    {
        $prepared = self::preparedState($idea);

        if ($prepared->isReadyForYou() && $prepared->post !== null) {
            return GooglePostResource::getUrl('edit', ['record' => (int) $prepared->post->getKey()]);
        }

        return GooglePostResource::getUrl('create').'?content_idea_id='.(int) $idea->getKey();
    }

    /**
     * One canonical prepared-work state per idea. A stored link is never enough:
     * the draft must be real, usable and still awaiting a human.
     */
    public static function preparedState(ContentIdea $idea): ContentOpportunityPreparedState
    {
        /** @var array<string, ContentOpportunityPreparedState> $cache */
        static $cache = [];

        $key = implode(':', [
            (string) $idea->getKey(),
            (string) $idea->status,
            (string) ($idea->prepared_as_post_id ?? ''),
            (string) ($idea->updated_at?->getTimestamp() ?? 0),
        ]);

        return $cache[$key] ??= app(ContentOpportunityPreparedStateResolver::class)->resolve($idea);
    }

    private static function useLater(ContentIdea $idea): void
    {
        if ($idea->status !== ContentIdea::STATUS_POST_NEXT) {
            return;
        }

        $idea->forceFill(['status' => ContentIdea::STATUS_GOOD_IDEA])->save();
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

        Notification::make()
            ->title(__('Idea dismissed.'))
            ->body(__('Greplio stops proposing this topic.'))
            ->success()
            ->send();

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
    public static function drawerSections(ContentIdea $idea): array
    {
        $points = array_values(array_filter((array) ($idea->key_points ?? []), 'is_string'));
        $evidence = array_values(array_filter((array) ($idea->evidence_basis ?? []), 'is_array'));
        $notes = trim((string) ($idea->customer_notes ?? ''));
        $why = trim((string) ($idea->why_now ?? ''));
        $angle = trim((string) ($idea->content_angle ?? ''));

        return [
            Section::make(__('What to post'))
                ->schema([
                    Placeholder::make('idea_location')->label(__('Location'))->content((string) ($idea->location?->name ?? '')),
                    Placeholder::make('idea_freshness')->label(__('Good to post'))->content($idea->freshnessLabel()),
                    Placeholder::make('idea_title')->label('')->content((string) $idea->title)->columnSpanFull(),
                    Placeholder::make('idea_customer_notes')
                        ->label(__('Your notes'))
                        ->visible($idea->isCustomerIdea() && $notes !== '')
                        ->content($notes)
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make(__('Why this idea'))
                ->schema([
                    Placeholder::make('idea_why')->label('')->content($why)->columnSpanFull(),
                ])
                ->visible($why !== ''),
            Section::make(__('What the post should cover'))
                ->schema([
                    Placeholder::make('idea_angle')->label('')->content($angle)->columnSpanFull(),
                    Placeholder::make('idea_points')
                        ->label('')
                        ->visible($points !== [])
                        ->content(new HtmlString(
                            '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
                            .implode('', array_map(fn (string $point): string => '<li>'.e($point).'</li>', $points))
                            .'</ul>',
                        ))
                        ->columnSpanFull(),
                ])
                ->visible($angle !== '' || $points !== []),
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
                        ->content(self::preparedState($idea)->isReadyForYou()
                            ? __('Greplio prepared the post — review it in Google Posts.')
                            : (self::preparedState($idea)->isHandled()
                                ? __('This topic is already finished in Google Posts.')
                                : __('Greplio can prepare the post for you.')))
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
            $detail = trim((string) ($entry['detail'] ?? ''));

            if ($label === '' && $detail === '') {
                continue;
            }

            $items[] = e($detail !== '' ? $detail : $label);
        }

        if ($items === []) {
            return '<p class="text-sm text-gray-500">'.e(__('Greplio is refreshing the basis for this idea.')).'</p>';
        }

        return '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
            .implode('', array_map(fn (string $item): string => '<li>'.$item.'</li>', $items))
            .'</ul>';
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
