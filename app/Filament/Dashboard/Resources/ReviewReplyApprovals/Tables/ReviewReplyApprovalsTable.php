<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyApprovals\Tables;

use App\Constants\ReviewReplyApprovalStatus;
use App\Models\ReviewReplyApproval;
use App\Services\Greplio\ReviewReplyApprovalService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ReviewReplyApprovalsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable(),
                TextColumn::make('review.rating')
                    ->label(__('Rating'))
                    ->suffix('/5'),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->limit(60),
                TextColumn::make('final_reply_text')
                    ->label(__('Final reply'))
                    ->limit(60),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        ReviewReplyApprovalStatus::PENDING => 'warning',
                        ReviewReplyApprovalStatus::PUBLISHED => 'success',
                        ReviewReplyApprovalStatus::REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('expires_at')
                    ->label(__('Expires'))
                    ->dateTime(config('app.datetime_format')),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                Action::make('approveAndPost')
                    ->label(__('Approve and post'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (ReviewReplyApproval $record): bool => $record->status === ReviewReplyApprovalStatus::PENDING)
                    ->requiresConfirmation()
                    ->action(function (ReviewReplyApproval $record, ReviewReplyApprovalService $service): void {
                        try {
                            $service->approveAndPublish($record, auth()->user());
                            Notification::make()->title(__('Reply approved and posted.'))->success()->send();
                        } catch (\Throwable $exception) {
                            Notification::make()->title(__('Could not post reply.'))->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('reject')
                    ->label(__('Reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (ReviewReplyApproval $record): bool => $record->status === ReviewReplyApprovalStatus::PENDING)
                    ->requiresConfirmation()
                    ->action(function (ReviewReplyApproval $record, ReviewReplyApprovalService $service): void {
                        $service->reject($record, auth()->user());
                        Notification::make()->title(__('Reply rejected.'))->warning()->send();
                    }),
                Action::make('editReply')
                    ->label(__('Edit reply'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (ReviewReplyApproval $record): bool => $record->status === ReviewReplyApprovalStatus::PENDING)
                    ->modalHeading(__('Edit reply before approval'))
                    ->schema([
                        Textarea::make('final_reply_text')
                            ->label(__('Reply text'))
                            ->required()
                            ->rows(8)
                            ->maxLength(2000),
                    ])
                    ->fillForm(fn (ReviewReplyApproval $record): array => [
                        'final_reply_text' => $record->final_reply_text ?? $record->suggested_reply_text,
                    ])
                    ->action(function (ReviewReplyApproval $record, ReviewReplyApprovalService $service, array $data): void {
                        $service->editFinalReply($record, (string) $data['final_reply_text'], auth()->user());
                        Notification::make()->title(__('Reply updated.'))->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
