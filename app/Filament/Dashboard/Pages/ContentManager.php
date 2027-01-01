<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\TableStandard;
use App\Models\BusinessContentItem;
use App\Models\Location;
use App\Models\PhotoRequest;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContentManager\PhotoRequestService;
use App\Services\ContentManager\WeeklyPostDraftService;
use App\Services\LocationAccessService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ContentManager extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.dashboard.pages.content-manager';

    protected static ?string $slug = 'locations/{location}/content';

    public int $locationId = 0;

    public ?int $focusedContentId = null;

    public string $articleTopic = '';

    public string $articleService = '';

    public string $photoRequestText = '';

    public string $scheduleFor = '';

    /** @var array<string, mixed> */
    public array $offerInput = [];

    /** @var array<string, mixed> */
    public array $eventInput = [];

    /** @var array<string, mixed>|null */
    public ?array $dryRun = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $content = request()->query('content');
        $this->focusedContentId = is_numeric($content) ? (int) $content : null;
    }

    public function getTitle(): string
    {
        return __('Posts & Calendar');
    }

    public function getSubheading(): ?string
    {
        return __('Posts I suggest for this business. Every draft stays private until you review it.');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function topics(): Collection
    {
        return app(ContentManagerService::class)->topics($this->location());
    }

    /**
     * @return Collection<int, BusinessContentItem>
     */
    public function items(): Collection
    {
        return $this->location()->businessContentItems()->latest('updated_at')->limit(50)->get();
    }

    /**
     * @return Collection<int, PhotoRequest>
     */
    public function photoRequests(): Collection
    {
        return $this->location()->photoRequests()->latest('updated_at')->limit(25)->get();
    }

    public function currentGeneration()
    {
        $period = app(WeeklyPostDraftService::class)->period($this->location());

        return $this->location()->businessContentGenerations()
            ->where('period_key', $period['period_key'])
            ->latest('id')
            ->first();
    }

    public function table(Table $table): Table
    {
        $statuses = collect(['draft', 'ready_for_review', 'awaiting_approval', 'approved', 'scheduled', 'deferred', 'rejected', 'cancelled', 'failed', 'published', 'verified'])
            ->mapWithKeys(fn (string $status): array => [$status => __($this->statusLabel($status))])->all();
        $types = collect(['gbp_post', 'educational_post', 'website_brief', 'website_article', 'offer', 'event', 'photo_request'])
            ->mapWithKeys(fn (string $type): array => [$type => $this->contentTypeLabel($type)])->all();
        $manages = fn (): bool => $this->canManage($this->location());
        $is = fn (BusinessContentItem $record, array $in): bool => $manages() && in_array($record->status, $in, true);
        $open = ['draft', 'awaiting_approval', 'ready_for_review'];

        return TableStandard::apply($table)
            ->query(fn () => $this->location()->businessContentItems()->getQuery()
                ->when($this->focusedContentId !== null, fn ($query) => $query->whereKey($this->focusedContentId)))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('title')->label(__('Title'))->weight('semibold')->wrap()->searchable()->sortable()
                    ->description(fn (BusinessContentItem $record): string => Str::limit((string) ($record->body ?: $record->summary), 90)),
                TextColumn::make('prepared_reason')->label(__('Why I prepared it'))->wrap()
                    ->state(fn (BusinessContentItem $record): string => (string) data_get($record->evidence, 'prepared_reason'))
                    ->placeholder('—'),
                TextColumn::make('content_type')->label(__('Type'))->badge()->color('info')->sortable()->formatStateUsing(fn (string $state): string => $this->contentTypeLabel($state)),
                TextColumn::make('status')->label(__('Status'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $statuses[$state] ?? $this->statusLabel($state))
                    ->color(fn (string $state): string => in_array($state, ['approved', 'scheduled', 'published', 'verified'], true) ? 'success' : (in_array($state, ['rejected', 'failed'], true) ? 'danger' : 'gray')),
                TextColumn::make('related_service')->label(__('Service'))->searchable()->sortable()->placeholder('—'),
                TextColumn::make('intended_publish_date')->label(__('Intended publishing date'))->wrap()
                    ->state(function (BusinessContentItem $record): ?string {
                        $date = data_get($record->evidence, 'intended_publish_date');
                        $parsed = filled($date) ? strtotime((string) $date) : false;

                        return $parsed === false ? null : date('M j, Y', $parsed);
                    })
                    ->placeholder(__('Choose after approval')),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->options(fn (): array => $this->location()->businessContentItems()->distinct()->pluck('status')
                        ->mapWithKeys(fn (string $status): array => [$status => $statuses[$status] ?? $this->statusLabel($status)])->all()),
                SelectFilter::make('content_type')->label(__('Type'))->options($types),
            ])
            ->recordActions([
                Action::make('approve')->label(__('Approve privately'))->icon('heroicon-o-check-circle')->link()
                    ->visible(fn (BusinessContentItem $record): bool => $is($record, $open))
                    ->requiresConfirmation()->modalHeading(__('Approve this exact text privately?'))
                    ->modalDescription(fn (BusinessContentItem $record): string => (string) ($record->body ?: $record->title).' '.__('This approval does not publish anything to Google.'))
                    ->modalSubmitActionLabel(__('Approve privately'))
                    ->action(fn (BusinessContentItem $record) => $this->approve($record->id)),
                Action::make('open')->label(__('Open'))->icon('heroicon-o-eye')->link()->color('gray')
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->modalHeading(fn (BusinessContentItem $record): string => (string) $record->title)
                    ->modalContent(fn (BusinessContentItem $record): View => view('filament.dashboard.pages.partials.content-details', ['item' => $record])),
                ActionGroup::make([
                    Action::make('edit')->label(__('Edit'))->icon('heroicon-o-pencil-square')
                        ->visible(fn (BusinessContentItem $record): bool => $is($record, ['draft', 'ready_for_review', 'awaiting_approval', 'approved', 'scheduled']))
                        ->fillForm(fn (BusinessContentItem $record): array => [
                            'headline' => (string) data_get($record->draft, 'headline', $record->summary),
                            'body' => (string) data_get($record->draft, 'body', $record->body),
                            'call_to_action' => (string) data_get($record->draft, 'call_to_action', $record->call_to_action),
                        ])
                        ->schema([
                            TextInput::make('headline')->label(__('Headline'))->required()->maxLength(100),
                            Textarea::make('body')->label(__('Post text'))->required()->rows(7)->maxLength(1500),
                            TextInput::make('call_to_action')->label(__('Closing line')),
                        ])
                        ->modalSubmitActionLabel(__('Save changes'))
                        ->action(fn (BusinessContentItem $record, array $data) => $this->updateContent($record->id, $data)),
                    Action::make('schedule')->label(__('Schedule'))->icon('heroicon-o-calendar')
                        ->visible(fn (BusinessContentItem $record): bool => $is($record, ['approved']))
                        ->schema([DateTimePicker::make('at')->label(__('Date and time'))->required()->seconds(false)])
                        ->modalSubmitActionLabel(__('Save'))
                        ->action(function (BusinessContentItem $record, array $data, Action $action): void {
                            $this->scheduleFor = (string) $data['at'];
                            $this->schedule($record->id);
                            $record->refresh()->status === 'scheduled' || $action->halt();
                        }),
                    Action::make('preview')->label(__('Preview publish'))->icon('heroicon-o-document-magnifying-glass')
                        ->visible(fn (BusinessContentItem $record): bool => $is($record, ['approved']))
                        ->action(fn (BusinessContentItem $record) => $this->showDryRun($record->id)),
                    Action::make('photo')->label(__('Request photo'))->icon('heroicon-o-camera')
                        ->visible(fn (BusinessContentItem $record): bool => $manages() && in_array($record->content_type, ['gbp_post', 'educational_post', 'offer', 'event'], true))
                        ->schema([TextInput::make('request')->label(__('What should the photo show?'))->maxLength(255)])
                        ->modalSubmitActionLabel(__('Save'))
                        ->action(function (BusinessContentItem $record, array $data): void {
                            $this->photoRequestText = (string) ($data['request'] ?? '');
                            $this->requestPhoto($record->id);
                        }),
                    Action::make('later')->label(__('Postpone'))->icon('heroicon-o-clock')
                        ->visible(fn (BusinessContentItem $record): bool => $is($record, ['awaiting_approval', 'approved', 'scheduled']))
                        ->action(fn (BusinessContentItem $record) => $this->defer($record->id)),
                    Action::make('reject')->label(__('Decline'))->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
                        ->visible(fn (BusinessContentItem $record): bool => $is($record, $open))
                        ->action(fn (BusinessContentItem $record) => $this->reject($record->id)),
                    Action::make('cancel')->label(__('Cancel item'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                        ->visible(fn (BusinessContentItem $record): bool => $manages() && ! in_array($record->status, ['cancelled', 'published', 'verified'], true))
                        ->action(fn (BusinessContentItem $record) => $this->cancel($record->id)),
                ])->label(__('More actions')),
            ])
            ->toolbarActions([
                BulkAction::make('cancelSelected')->label(__('Cancel selected'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                    ->visible($manages)->deselectRecordsAfterCompletion()
                    ->action(function (Records $records): void {
                        $records->reject(fn (BusinessContentItem $record): bool => in_array($record->status, ['cancelled', 'published', 'verified'], true))
                            ->each(fn (BusinessContentItem $record) => app(ContentManagerService::class)->cancel($this->location(), auth()->user(), $record->id));
                        Notification::make()->title(__('Cancelled.'))->success()->send();
                    }),
            ])
            ->checkIfRecordIsSelectableUsing(fn (BusinessContentItem $record): bool => ! in_array($record->status, ['cancelled', 'published', 'verified'], true))
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('Nothing is here yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('Prepare a suggested post, or add an offer, event or article.')));
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        $manages = fn (): bool => $this->canManage($this->location());

        return [
            Action::make('addOffer')->label(__('Add offer'))->icon('heroicon-o-tag')->visible($manages)
                ->modalHeading(__('A real offer'))->modalSubmitActionLabel(__('Save for review'))
                ->schema([
                    TextInput::make('title')->label(__('Offer title'))->required(),
                    Textarea::make('description')->label(__('Description'))->rows(3)->required(),
                    DatePicker::make('start_date')->label(__('Starts'))->required(),
                    DatePicker::make('end_date')->label(__('Ends'))->required()->afterOrEqual('start_date'),
                    TextInput::make('terms')->label(__('Terms and conditions'))->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->offerInput = array_filter($data, filled(...));
                    $this->prepareOffer();
                    // The input stays when it could not be saved.
                    $this->offerInput === [] || $action->halt();
                }),
            Action::make('addEvent')->label(__('Add event'))->icon('heroicon-o-calendar-days')->color('gray')->visible($manages)
                ->modalHeading(__('A real event'))->modalSubmitActionLabel(__('Save for review'))
                ->schema([
                    TextInput::make('title')->label(__('Event name'))->required(),
                    Textarea::make('description')->label(__('Description'))->rows(3)->required(),
                    DateTimePicker::make('start_at')->label(__('Starts'))->required()->seconds(false),
                    DateTimePicker::make('end_at')->label(__('Ends'))->required()->seconds(false)->after('start_at'),
                    TextInput::make('timezone')->label(__('Time zone'))->placeholder('America/Chicago')->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->eventInput = $data;
                    $this->prepareEvent();
                    $this->eventInput === [] || $action->halt();
                }),
            Action::make('writeArticle')->label(__('Write article'))->icon('heroicon-o-document-text')->color('gray')->visible($manages)
                ->modalHeading(__('Website article'))->modalDescription(__('Give me a genuine customer question and I will prepare a draft you can copy to your website.'))
                ->modalSubmitActionLabel(__('Prepare article'))
                ->schema([
                    TextInput::make('topic')->label(__('Article topic'))->required(),
                    TextInput::make('service')->label(__('Related service (optional)')),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->articleTopic = $data['topic'];
                    $this->articleService = (string) ($data['service'] ?? '');
                    $this->generateArticle();
                    $this->articleTopic === '' || $action->halt();
                }),
        ];
    }

    public function generate(?int $opportunityId = null): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $item = app(ContentManagerService::class)->generateDraft($location, auth()->user(), $opportunityId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()
            ->title($item->wasRecentlyCreated ? __('I prepared this post for your review.') : __('This post is already in your queue.'))
            ->success()
            ->send();
    }

    public function generateArticle(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->generateArticle(
                $location,
                auth()->user(),
                trim($this->articleTopic),
                trim($this->articleService),
            );
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->articleTopic = '';
        $this->articleService = '';
        Notification::make()->title(__('I prepared the article brief and draft for your review.'))->success()->send();
    }

    public function prepareOffer(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->prepareOffer($location, auth()->user(), $this->offerInput);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->offerInput = [];
        Notification::make()->title(__('Offer saved for review. Nothing will be published without approval.'))->success()->send();
    }

    public function prepareEvent(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->prepareEvent($location, auth()->user(), $this->eventInput);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->eventInput = [];
        Notification::make()->title(__('Event saved for review. Nothing will be published without approval.'))->success()->send();
    }

    public function requestPhoto(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $item = app(ContentManagerService::class)->requestPhoto($location, auth()->user(), $this->photoRequestText, $contentId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->photoRequestText = '';
        $url = data_get($item->media_request, 'upload_url');
        Notification::make()
            ->title(__('I asked for the photo and kept this post pending.'))
            ->body($url ? __('Upload link:').' '.$url : '')
            ->success()
            ->send();
    }

    public function approvePhoto(int $photoId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(PhotoRequestService::class)->approve($location, auth()->user(), $photoId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Photograph approved for reuse.'))->success()->send();
    }

    public function rejectPhoto(int $photoId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(PhotoRequestService::class)->reject($location, auth()->user(), $photoId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Photograph rejected.'))->success()->send();
    }

    public function approve(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->approve($location, auth()->user(), $contentId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Approved. It is stored safely and remains unpublished. External publishing is not available yet.'))->success()->send();
    }

    public function reject(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->reject($location, auth()->user(), $contentId);
        Notification::make()->title(__('Declined and remembered. I will not prepare this same post again.'))->success()->send();
    }

    public function defer(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->defer($location, auth()->user(), $contentId);
        Notification::make()->title(__('Saved for later.'))->success()->send();
    }

    /** @param array<string, mixed> $draft */
    public function updateContent(int $contentId, array $draft): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->updateDraft($location, auth()->user(), $contentId, $draft);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Changes saved for your review. Nothing was published.'))->success()->send();
    }

    public function cancel(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->cancel($location, auth()->user(), $contentId);
        Notification::make()->title(__('Cancelled.'))->success()->send();
    }

    public function schedule(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->schedule($location, auth()->user(), $contentId, $this->scheduleFor);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->scheduleFor = '';
        Notification::make()->title(__('Scheduled in Greplio. No provider has received it yet.'))->success()->send();
    }

    public function showDryRun(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        $item = $this->items()->firstWhere('id', $contentId);
        abort_if(! $item instanceof BusinessContentItem, 404);
        $this->dryRun = app(ContentManagerService::class)->dryRunPayload($item);
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function contentTypeLabel(string $type): string
    {
        return match ($type) {
            'gbp_post' => __('Google post'),
            'educational_post' => __('Educational post'),
            'website_brief' => __('Website brief'),
            'website_article' => __('Website article'),
            'offer' => __('Offer'),
            'event' => __('Event'),
            'photo_request' => __('Photo request'),
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }

    public function statusLabel(string $status): string
    {
        return match ($status) {
            'awaiting_approval', 'ready_for_review' => __('Ready for review'),
            'deferred' => __('Postponed'),
            'rejected' => __('Declined'),
            'pending' => __('Preparing'),
            'failed' => __('Could not prepare'),
            default => __(str_replace('_', ' ', ucfirst($status))),
        };
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }

    private function failNotification(\Throwable $exception): void
    {
        Notification::make()
            ->title(__("I couldn't prepare that content."))
            ->body(mb_substr($exception->getMessage(), 0, 300))
            ->danger()
            ->send();
    }
}
