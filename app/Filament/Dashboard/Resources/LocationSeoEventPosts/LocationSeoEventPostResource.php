<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPosts;

use App\Filament\Dashboard\Resources\LocationSeoEventPosts\Pages\ListLocationSeoEventPosts;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\LocationSeoEventPostDraftService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LocationSeoEventPostResource extends Resource
{
    protected static ?string $model = LocationSeoEventOpportunity::class;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Location SEO Event Posts';

    protected static ?string $modelLabel = 'Event Post';

    protected static ?string $pluralModelLabel = 'Location SEO Event Posts';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()->sortable(),

                TextColumn::make('source_info')
                    ->label(__('Event / Source'))
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        $parts = [$record->title];
                        if ($record->source_domain) {
                            $parts[] = $record->source_domain;
                        }

                        return implode(' · ', $parts);
                    })
                    ->description(fn (LocationSeoEventOpportunity $r): ?string => $r->event_date?->toDateString())
                    ->searchable(['title', 'source_domain']),

                TextColumn::make('fit_badge')
                    ->label(__('Fit'))
                    ->badge()
                    ->state(function (LocationSeoEventOpportunity $r): string {
                        $draft = $r->eventPostDraft;
                        if ($draft && ($draft->metadata['applicability'] ?? null)) {
                            return $draft->metadata['applicability'];
                        }

                        return self::rawFitState($r);
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'good_fit' => __('Good fit'),
                        'verify_first' => __('Verify first'),
                        'not_suitable' => __('Not suitable'),
                        'outdated' => __('Outdated'),
                        default => (string) str($state)->replace('_', ' ')->headline(),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'good_fit' => 'success',
                        'verify_first' => 'warning',
                        'not_suitable', 'outdated' => 'gray',
                        default => 'gray',
                    }),

                TextColumn::make('draft_preview')
                    ->label(__('Suggested post'))
                    ->state(function (LocationSeoEventOpportunity $record): ?string {
                        $draft = $record->eventPostDraft;
                        if ($draft && $draft->suggested_post_text) {
                            return Str::limit($draft->suggested_post_text, 100);
                        }
                        $m = $draft?->metadata ?? [];

                        return $m['skipped_reason'] ?? $m['applicability_reason'] ?? null;
                    })
                    ->limit(100),

                TextColumn::make('verify_note')
                    ->label(__('What to verify'))
                    ->state(function (LocationSeoEventOpportunity $record): ?string {
                        $m = $record->eventPostDraft?->metadata ?? [];

                        return $m['what_to_verify'] ?? null;
                    })
                    ->limit(80),

                TextColumn::make('post_status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        $draft = $record->eventPostDraft;
                        if (! $draft) {
                            return LocationSeoEventPostDraftService::STATUS_NOT_GENERATED;
                        }
                        $m = $draft->metadata ?? [];

                        return $m['applicability'] === 'not_suitable' || $m['applicability'] === 'outdated'
                            ? LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE
                            : ($draft->suggested_post_text ? LocationSeoEventPostDraftService::STATUS_DRAFT_READY : LocationSeoEventPostDraftService::STATUS_NOT_GENERATED);
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        LocationSeoEventPostDraftService::STATUS_DRAFT_READY => __('Draft ready'),
                        LocationSeoEventPostDraftService::STATUS_NEEDS_REVIEW => __('Needs review'),
                        LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE => __('Not suitable'),
                        LocationSeoEventPostDraftService::STATUS_NOT_GENERATED => __('Not generated'),
                        default => (string) str($state)->replace('_', ' ')->headline(),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        LocationSeoEventPostDraftService::STATUS_DRAFT_READY => 'success',
                        LocationSeoEventPostDraftService::STATUS_NEEDS_REVIEW => 'warning',
                        LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE, LocationSeoEventPostDraftService::STATUS_NOT_GENERATED => 'gray',
                        default => 'gray',
                    }),

                TextColumn::make('publish_status')
                    ->label(__('Publish'))
                    ->badge()
                    ->state(function (LocationSeoEventOpportunity $record): ?string {
                        $draft = $record->eventPostDraft;
                        if (! $draft || blank($draft->publish_status)) {
                            return null;
                        }

                        return $draft->publish_status;
                    })
                    ->formatStateUsing(fn (?string $state): string => $state ? __(str($state)->replace('_', ' ')->headline()->toString()) : __('—'))
                    ->color(fn (?string $state): string => match ($state) {
                        BundleGooglePostPublisher::STATUS_PUBLISHED => 'success',
                        BundleGooglePostPublisher::STATUS_SUBMITTED,
                        BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE => 'info',
                        BundleGooglePostPublisher::STATUS_READY => 'success',
                        BundleGooglePostPublisher::STATUS_REJECTED,
                        BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION => 'danger',
                        BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(),
            ])
            ->defaultSort('location.name', 'asc')
            ->filters([
                SelectFilter::make('queue')
                    ->label(__('View'))
                    ->options([
                        'queue' => __('Review Queue'),
                        'good_fit' => __('Good fit'),
                        'verify_first' => __('Verify first'),
                        'dismissed' => __('Dismissed'),
                        'not_suitable' => __('Not suitable'),
                        'outdated' => __('Outdated'),
                        'all' => __('All'),
                    ])
                    ->default('queue')
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? 'queue';
                        match ($value) {
                            'queue' => $query->whereNotIn('owner_action_v2', ['skip', 'historical'])
                                ->where(function ($q) {
                                    $q->whereHas('eventPostDraft', fn ($q2) => $q2->whereIn('metadata->applicability', ['good_fit', 'verify_first']))->orWhereDoesntHave('eventPostDraft');
                                }),
                            'good_fit' => $query->whereHas('eventPostDraft', fn ($q) => $q->whereJsonContains('metadata->applicability', 'good_fit')),
                            'verify_first' => $query->whereHas('eventPostDraft', fn ($q) => $q->whereJsonContains('metadata->applicability', 'verify_first')),
                            'dismissed' => $query->where('owner_action_v2', 'skip'),
                            'not_suitable' => $query->where(function (Builder $q): void {
                                $q->whereHas('eventPostDraft', fn ($q2) => $q2->whereJsonContains('metadata->applicability', 'not_suitable'))
                                    ->orWhere('owner_action_v2', 'skip');
                            }),
                            'outdated' => $query->where('owner_action_v2', 'historical'),
                            'all' => $query,
                            default => $query,
                        };
                    }),

                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->relationship('location', 'name'),

                SelectFilter::make('fit')
                    ->label(__('Fit'))
                    ->options([
                        'good_fit' => __('Good fit'),
                        'verify_first' => __('Verify first'),
                        'not_suitable' => __('Not suitable'),
                        'outdated' => __('Outdated'),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (! $value) {
                            return;
                        }
                        $query->whereHas('eventPostDraft', fn ($q) => $q->whereJsonContains('metadata->applicability', $value));
                    }),
            ])
            ->defaultPaginationPageOption(25)
            ->actions([
                Action::make('view')
                    ->label(__('View draft'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (LocationSeoEventOpportunity $r): string => $r->title ?? 'View draft')
                    ->modalContent(function (LocationSeoEventOpportunity $r): View {
                        $draft = $r->eventPostDraft;
                        $m = $draft?->metadata ?? [];

                        return view('filament.dashboard.location-seo-event-posts.view-draft', [
                            'record' => $r,
                            'draft' => $draft,
                            'meta' => $m,
                        ]);
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),

                Action::make('copy')
                    ->label(__('Copy'))
                    ->icon(Heroicon::OutlinedClipboard)
                    ->action(function (LocationSeoEventOpportunity $r): void {
                        Notification::make()
                            ->title(__('Draft ready to copy'))
                            ->body(Str::limit($r->eventPostDraft?->suggested_post_text ?? '', 100))
                            ->success()
                            ->send();
                    }),

                Action::make('editPost')
                    ->label(__('Edit post'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => $r->eventPostDraft !== null)
                    ->schema([
                        Textarea::make('post_text')
                            ->label(__('Post copy'))
                            ->required()
                            ->maxLength(1500)
                            ->rows(6),
                        TextInput::make('post_image_url')
                            ->label(__('Image URL'))
                            ->url()
                            ->helperText(__('Use an image URL the customer selected. Greplio will not auto-generate or publish without review.')),
                        TextInput::make('post_image_alt')
                            ->label(__('Image alt text'))
                            ->maxLength(255),
                        Placeholder::make('image_preview')
                            ->label(__('Image preview'))
                            ->content(fn (Get $get): ?HtmlString => filled($get('post_image_url'))
                                ? new HtmlString('<img src="'.e((string) $get('post_image_url')).'" alt="'.e((string) ($get('post_image_alt') ?? '')).'" class="max-h-48 rounded-lg border border-gray-200 dark:border-gray-800" />')
                                : null)
                            ->columnSpanFull(),
                    ])
                    ->fillForm(fn (LocationSeoEventOpportunity $r): array => [
                        'post_text' => $r->eventPostDraft?->suggested_post_text ?? '',
                        'post_image_url' => $r->eventPostDraft?->post_image_url,
                        'post_image_alt' => $r->eventPostDraft?->post_image_alt,
                    ])
                    ->action(function (LocationSeoEventOpportunity $r, array $data): void {
                        if ($r->eventPostDraft === null) {
                            return;
                        }

                        $r->eventPostDraft->update([
                            'suggested_post_text' => $data['post_text'],
                            'post_image_url' => $data['post_image_url'] ?? null,
                            'post_image_alt' => $data['post_image_alt'] ?? null,
                            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
                        ]);

                        Notification::make()->title(__('Post updated and ready for review.'))->success()->send();
                    }),

                Action::make('publishPost')
                    ->label(__('Publish to Google'))
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => $r->eventPostDraft !== null
                        && ! in_array($r->eventPostDraft->publish_status, [
                            BundleGooglePostPublisher::STATUS_SUBMITTED,
                            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
                            BundleGooglePostPublisher::STATUS_PUBLISHED,
                        ], true))
                    ->action(function (LocationSeoEventOpportunity $r, BundleGooglePostPublisher $publisher): void {
                        try {
                            $publisher->publish($r->eventPostDraft);
                            Notification::make()->title(__('Post submitted to Google publishing.'))->success()->send();
                        } catch (\Throwable $exception) {
                            Notification::make()->title(__('Could not publish post.'))->body($exception->getMessage())->danger()->send();
                        }
                    }),

                Action::make('reconcilePost')
                    ->label(__('Check publication status'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => filled($r->eventPostDraft?->provider_post_id))
                    ->action(function (LocationSeoEventOpportunity $r, BundleGooglePostPublisher $publisher): void {
                        $post = $publisher->reconcile($r->eventPostDraft);
                        Notification::make()
                            ->title(__('Publication status updated.'))
                            ->body(__('Status: :status', ['status' => $post->publish_status]))
                            ->success()
                            ->send();
                    }),

                Action::make('source')
                    ->label(__('Source'))
                    ->icon(Heroicon::OutlinedLink)
                    ->url(fn (LocationSeoEventOpportunity $r): ?string => $r->source_url)
                    ->openUrlInNewTab(),

                Action::make('maps')
                    ->label(__('Maps'))
                    ->icon(Heroicon::OutlinedMapPin)
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => $r->location !== null && filled($r->location->city))
                    ->url(function (LocationSeoEventOpportunity $r): string {
                        $query = implode(' ', array_filter([
                            $r->location?->name,
                            $r->location?->city,
                            $r->location?->state,
                            $r->location?->country,
                        ]));

                        return 'https://www.google.com/maps/search/?api=1&query='.urlencode($query);
                    })
                    ->openUrlInNewTab(),

                Action::make('regenerate')
                    ->label(__('Regenerate'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->visible(function (LocationSeoEventOpportunity $r): bool {
                        if (in_array($r->owner_action_v2, ['skip', 'historical'], true)) {
                            return false;
                        }
                        $m = $r->eventPostDraft?->metadata ?? [];
                        $fit = $m['applicability'] ?? null;

                        return in_array($fit, ['good_fit', 'verify_first'], true);
                    })
                    ->requiresConfirmation()
                    ->modalDescription(function (LocationSeoEventOpportunity $r): string {
                        $m = $r->eventPostDraft?->metadata ?? [];

                        return ($m['applicability'] ?? '') === 'verify_first'
                            ? __('Verify the source is still relevant before regenerating.')
                            : __('A new Brand Voice-aware draft will replace the current one.');
                    })
                    ->action(function (LocationSeoEventOpportunity $r): void {
                        $svc = app(LocationSeoEventPostDraftService::class);
                        $result = $svc->evaluate($r, $r->location, $r->tenant);
                        if ($result['draft_status'] !== LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE) {
                            $svc->persist(Filament::getTenant()?->id ?? $r->tenant_id, $r, $result);
                        }
                        Notification::make()->title(__('Draft regenerated'))->success()->send();
                    }),

                Action::make('dismiss')
                    ->label(__('Dismiss'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => $r->owner_action_v2 !== 'skip')
                    ->form([
                        Select::make('reason')
                            ->label(__('Reason'))
                            ->options([
                                'not_relevant' => __('Not relevant'),
                                'wrong_source' => __('Wrong event/source'),
                                'outdated' => __('Outdated'),
                                'not_good_fit' => __('Not a good fit'),
                                'duplicate' => __('Duplicate'),
                                'other' => __('Other'),
                            ])
                            ->required(),
                        Textarea::make('note')
                            ->label(__('Note (optional)')),
                    ])
                    ->action(function (LocationSeoEventOpportunity $r, array $data): void {
                        $r->update([
                            'owner_action_v2' => 'skip',
                            'owner_explanation' => ($data['reason'] ?? '').($data['note'] ? ': '.$data['note'] : ''),
                        ]);
                        Notification::make()->title(__('Dismissed'))->success()->send();
                    }),

                Action::make('reopen')
                    ->label(__('Reopen'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('info')
                    ->visible(fn (LocationSeoEventOpportunity $r): bool => $r->owner_action_v2 === 'skip')
                    ->requiresConfirmation()
                    ->action(function (LocationSeoEventOpportunity $r): void {
                        $r->update(['owner_action_v2' => '', 'owner_explanation' => null]);
                        Notification::make()->title(__('Reopened'))->success()->send();
                    }),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('is_duplicate_canonical', true)
            ->with(['location', 'eventPostDraft'])
            ->tap(fn (Builder $q): Builder => LocationScopedDashboardResource::scope($q));
    }

    /**
     * @return int[]
     */
    public static function summaryCounts(): array
    {
        $tenantId = Filament::getTenant()?->id;
        if (! $tenantId) {
            return ['good_fit' => 0, 'verify_first' => 0, 'not_suitable' => 0, 'outdated' => 0, 'showing' => 0];
        }

        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->whereNotIn('owner_action_v2', ['skip', 'historical']);

        $goodFit = (clone $base)->whereHas('eventPostDraft', fn ($q) => $q->whereJsonContains('metadata->applicability', 'good_fit'))->count();
        $verifyFirst = (clone $base)->whereHas('eventPostDraft', fn ($q) => $q->whereJsonContains('metadata->applicability', 'verify_first'))->count();
        $notSuitable = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->whereIn('owner_action_v2', ['skip', 'historical'])
            ->count();
        $outdated = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'historical')
            ->count();

        return [
            'good_fit' => $goodFit,
            'verify_first' => $verifyFirst,
            'not_suitable' => $notSuitable,
            'outdated' => $outdated,
            'showing' => $goodFit + $verifyFirst,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListLocationSeoEventPosts::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id;
    }

    public static function canDeleteAny(): bool
    {
        return true;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null && auth()->user() !== null;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    private static function rawFitState(LocationSeoEventOpportunity $r): string
    {
        if (in_array($r->owner_action_v2, ['skip'], true)) {
            return 'not_suitable';
        }
        if (in_array($r->owner_action_v2, ['historical'], true)) {
            return 'outdated';
        }

        return $r->event_record_type === 'event_source_page' ? 'verify_first' : 'good_fit';
    }
}
