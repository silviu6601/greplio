<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Tables;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationDelivery;
use App\Services\Greplio\InAppNotificationService;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use App\Services\Greplio\Notifications\GreplioNotificationRelatedRecordResolver;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AlertNotificationDeliveriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                IconColumn::make('read_at')
                    ->label(__('Read'))
                    ->boolean()
                    ->state(fn (AlertNotificationDelivery $record): bool => $record->read_at !== null),
                TextColumn::make('alert.title')
                    ->label(__('Summary'))
                    ->searchable()
                    ->limit(50),
                TextColumn::make('alert.alert_type')
                    ->label(__('Event Type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertType::options()[$state] ?? str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('channel')
                    ->label(__('Channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AlertNotificationChannel::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state, AlertNotificationDelivery $record): string => $record->read_at !== null && $record->channel === AlertNotificationChannel::IN_APP ? __('Read') : (AlertNotificationDeliveryStatus::options()[$state] ?? str($state)->headline()->toString()))
                    ->color(fn (string $state, AlertNotificationDelivery $record): string => match (true) {
                        $record->read_at !== null && $record->channel === AlertNotificationChannel::IN_APP => 'success',
                        $state === AlertNotificationDeliveryStatus::SENT => 'success',
                        $state === AlertNotificationDeliveryStatus::FAILED => 'danger',
                        $state === AlertNotificationDeliveryStatus::SKIPPED => 'warning',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('alert.severity')
                    ->label(__('Severity'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('alert.location.name')
                    ->label(__('Location'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label(__('User'))
                    ->placeholder(__('Tenant-wide'))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('related_record')
                    ->label(__('Related'))
                    ->state(fn (AlertNotificationDelivery $record): string => app(GreplioNotificationRelatedRecordResolver::class)->labelFor($record))
                    ->toggleable(),
                TextColumn::make('reason')
                    ->label(__('Reason'))
                    ->state(fn (AlertNotificationDelivery $record): ?string => $record->metadata['reason'] ?? $record->error_message)
                    ->limit(70)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('read_at')
                    ->label(__('Read At'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                Filter::make('unread')
                    ->label(__('Unread'))
                    ->query(fn (Builder $query): Builder => $query->whereNull('read_at')),
                SelectFilter::make('channel')
                    ->label(__('Channel'))
                    ->options(AlertNotificationChannel::options()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(AlertNotificationDeliveryStatus::options()),
                SelectFilter::make('alert_type')
                    ->label(__('Event Type'))
                    ->options(GreplioAlertType::options())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('alert', fn (Builder $query): Builder => $query->where('alert_type', $data['value']))
                        : $query),
            ])
            ->headerActions([
                Action::make('markAllRead')
                    ->label(__('Mark all as read'))
                    ->action(function (InAppNotificationService $service): void {
                        $count = $service->markAllRead(Filament::getTenant(), auth()->user());

                        Notification::make()
                            ->title(__('Marked :count notifications as read.', ['count' => $count]))
                            ->success()
                            ->send();
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('markRead')
                    ->label(__('Mark Read'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->channel === AlertNotificationChannel::IN_APP && $record->read_at === null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->markRead(Filament::getTenant(), auth()->user(), $record)),
                Action::make('markUnread')
                    ->label(__('Mark Unread'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->channel === AlertNotificationChannel::IN_APP && $record->read_at !== null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->markUnread(Filament::getTenant(), auth()->user(), $record)),
                Action::make('dismiss')
                    ->label(__('Dismiss'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->channel === AlertNotificationChannel::IN_APP && $record->dismissed_at === null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->dismiss(Filament::getTenant(), auth()->user(), $record)),
                Action::make('retry')
                    ->label(__('Retry failed delivery'))
                    ->visible(fn (AlertNotificationDelivery $record, InAppNotificationService $service): bool => $record->status === AlertNotificationDeliveryStatus::FAILED
                        && in_array($record->channel, [AlertNotificationChannel::EMAIL, AlertNotificationChannel::SMS, AlertNotificationChannel::SLACK, AlertNotificationChannel::TEAMS], true)
                        && $service->canViewTenantAudit(Filament::getTenant(), auth()->user()))
                    ->requiresConfirmation()
                    ->action(function (AlertNotificationDelivery $record, GreplioNotificationDeliveryService $service): void {
                        $service->retryFailedDelivery(Filament::getTenant(), $record);

                        Notification::make()
                            ->title(__('Retry queued.'))
                            ->success()
                            ->send();
                    }),
                Action::make('openRelated')
                    ->label(__('Open related record'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => self::relatedRecordUrl($record) !== null)
                    ->url(fn (AlertNotificationDelivery $record): string => self::relatedRecordUrl($record) ?? '#'),
                DeleteAction::make()
                    ->visible(fn (AlertNotificationDelivery $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected notifications?')),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('No notifications yet'))
            ->emptyStateDescription(__('Greplio alert deliveries and inbox notifications will appear here.'));
    }

    private static function relatedRecordUrl(AlertNotificationDelivery $record): ?string
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        $resolver = app(GreplioNotificationRelatedRecordResolver::class);
        $resolved = $resolver->resolve($record);

        if ($tenant === null || $user === null || $resolved === null) {
            return null;
        }

        return $resolver->urlFor($user, $tenant, $resolved);
    }
}
