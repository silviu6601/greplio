<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ReviewReplyDraftResource extends Resource
{
    protected static ?string $model = ReviewReplyDraft::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('draft_text')
                    ->label(__('Draft'))
                    ->limit(100)
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('reply_strategy')
                    ->label(__('Strategy'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->replace('_', ' ')->headline()->toString()))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('metadata.fallback_used')
                    ->label(__('Fallback'))
                    ->badge()
                    ->state(fn (ReviewReplyDraft $record): bool => (bool) data_get($record->metadata, 'fallback_used', false))
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Yes') : __('No'))
                    ->toggleable(),
                TextColumn::make('risk_level')
                    ->label(__('Risk'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('sentiment')
                    ->label(__('Sentiment'))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('requires_approval')
                    ->label(__('Approval Required'))
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Yes') : __('No'))
                    ->sortable(),
                TextColumn::make('approvedByUser.name')
                    ->label(__('Approved By'))
                    ->toggleable(),
                TextColumn::make('approved_at')
                    ->label(__('Approved At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('rejectedByUser.name')
                    ->label(__('Rejected By'))
                    ->toggleable(),
                TextColumn::make('rejected_at')
                    ->label(__('Rejected At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('rejection_reason')
                    ->label(__('Rejection Reason'))
                    ->limit(80)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewReplyDraftStatus::DRAFT => __('Draft'),
                        ReviewReplyDraftStatus::PENDING_REVIEW => __('Pending Review'),
                        ReviewReplyDraftStatus::NEEDS_APPROVAL => __('Needs Approval'),
                        ReviewReplyDraftStatus::APPROVED => __('Approved'),
                        ReviewReplyDraftStatus::REJECTED => __('Rejected'),
                        ReviewReplyDraftStatus::NEEDS_CHANGES => __('Needs Changes'),
                        ReviewReplyDraftStatus::ARCHIVED => __('Archived'),
                    ]),
                SelectFilter::make('requires_approval')
                    ->label(__('Approval Required'))
                    ->options([
                        1 => __('Yes'),
                        0 => __('No'),
                    ]),
            ])
            ->recordActions([
                Action::make('editDraft')
                    ->label(__('Edit Draft'))
                    ->visible(fn (): bool => self::canManageReviewDrafts())
                    ->schema([
                        Textarea::make('draft_text')
                            ->label(__('Draft'))
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->fillForm(fn (ReviewReplyDraft $record): array => [
                        'draft_text' => $record->draft_text,
                    ])
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data) => $service->updateDraftText($record, auth()->user(), Filament::getTenant(), $data['draft_text'])),
                Action::make('regenerate')
                    ->label(__('Regenerate'))
                    ->visible(fn (): bool => self::canManageReviewDrafts())
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->regenerate($record, auth()->user(), Filament::getTenant())),
                Action::make('approve')
                    ->label(__('Approve'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::APPROVED && self::canManageReviewDrafts())
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->approve($record, auth()->user(), Filament::getTenant())),
                Action::make('reject')
                    ->label(__('Reject'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::REJECTED && self::canManageReviewDrafts())
                    ->schema([
                        Textarea::make('rejection_reason')
                            ->label(__('Reason'))
                            ->maxLength(1000),
                    ])
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data) => $service->reject($record, auth()->user(), Filament::getTenant(), $data['rejection_reason'] ?? null)),
                Action::make('reset')
                    ->label(__('Reset to Draft'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status === ReviewReplyDraftStatus::REJECTED && self::canManageReviewDrafts())
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->resetRejectedToDraft($record, auth()->user(), Filament::getTenant())),
                Action::make('needsApproval')
                    ->label(__('Request Approval'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::NEEDS_APPROVAL && self::canManageReviewDrafts())
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->markNeedsApproval($record, auth()->user(), Filament::getTenant())),
                Action::make('needsChanges')
                    ->label(__('Needs Changes'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::NEEDS_CHANGES && self::canManageReviewDrafts())
                    ->schema([
                        Textarea::make('rejection_reason')
                            ->label(__('Notes'))
                            ->maxLength(1000),
                    ])
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data) => $service->markNeedsChanges($record, auth()->user(), Filament::getTenant(), $data['rejection_reason'] ?? null)),
                Action::make('archive')
                    ->label(__('Archive'))
                    ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::ARCHIVED && self::canManageReviewDrafts())
                    ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->archive($record, auth()->user(), Filament::getTenant())),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReplyDrafts::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['analysisResult', 'location', 'review', 'riskAlert', 'approvedByUser', 'rejectedByUser'])
            ->where('tenant_id', Filament::getTenant()->id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canUpdate(Model $record): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Review Management');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewReplyDraft::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationLabel(): string
    {
        return __('Reply Drafts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reply Drafts');
    }

    public static function getModelLabel(): string
    {
        return __('Reply Draft');
    }

    private static function canManageReviewDrafts(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }
}
