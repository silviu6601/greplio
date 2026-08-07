<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas;

use App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas\Pages\ListLocationSeoEventPostIdeas;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventPostIdea;
use App\Services\Greplio\LocationSeoEventPostIdeaService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LocationSeoEventPostIdeaResource extends Resource
{
    protected static ?string $model = LocationSeoEventPostIdea::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Local Event Post Ideas';

    protected static ?string $modelLabel = 'Post Idea';

    protected static ?string $pluralModelLabel = 'Local Event Post Ideas';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('title')
                    ->label(__('Post idea'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('suggested_post_short_text')
                    ->label(__('Suggested post'))
                    ->limit(100),

                TextColumn::make('why_this_helps')
                    ->label(__('Why this helps'))
                    ->limit(80),

                TextColumn::make('what_to_verify')
                    ->label(__('What to verify'))
                    ->limit(80),

                TextColumn::make('theme')
                    ->label(__('Theme'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'local_concerts' => __('Concerts'),
                        'nightlife_plans' => __('Nightlife'),
                        'local_festivals' => __('Festivals'),
                        'sports_watch' => __('Sports'),
                        'rooftop_evening' => __('Rooftop'),
                        'weekend_plans' => __('Weekend'),
                        'seasonal_bar_pub' => __('Seasonal'),
                        default => (string) str($state ?? '')->replace('_', ' ')->headline(),
                    }),

                TextColumn::make('needs_source_check')
                    ->label(__('Verify'))
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Source check') : __('Ready'))
                    ->color(fn (bool $state): string => $state ? 'warning' : 'success'),

                TextColumn::make('source_count')
                    ->label(__('Sources'))
                    ->sortable(),
            ])
            ->defaultSort('generated_at', 'desc')
            ->emptyStateHeading(__('No post ideas yet'))
            ->emptyStateDescription(__('Greplio will generate Brand Voice-aware post ideas from local events. Check back soon.'))
            ->actions([
                ActionGroup::make([
                    Action::make('view')
                        ->label(__('View draft'))
                        ->icon(Heroicon::OutlinedEye)
                        ->modalHeading(fn (LocationSeoEventPostIdea $record): string => $record->title ?? __('View draft'))
                        ->modalDescription(fn (LocationSeoEventPostIdea $record): ?string => $record->location?->name)
                        ->modalContent(fn (LocationSeoEventPostIdea $record): View => view(
                            'filament.dashboard.location-seo-event-post-ideas.view-draft',
                            ['idea' => $record],
                        ))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Close')),

                    Action::make('copy')
                        ->label(__('Copy draft'))
                        ->icon(Heroicon::OutlinedClipboard)
                        ->action(function (LocationSeoEventPostIdea $record): void {
                            Notification::make()
                                ->title(__('Draft ready to copy'))
                                ->body(Str::limit($record->suggested_post_text ?? '', 100))
                                ->success()
                                ->send();
                        }),

                    Action::make('dismiss')
                        ->label(__('Dismiss'))
                        ->icon(Heroicon::OutlinedXMark)
                        ->color('gray')
                        ->requiresConfirmation()
                        ->action(function (LocationSeoEventPostIdea $record): void {
                            $record->update(['dismissed_at' => now()]);
                            Notification::make()
                                ->title(__('Idea hidden'))
                                ->success()
                                ->send();
                        }),

                    Action::make('complete')
                        ->label(__('Mark done'))
                        ->icon(Heroicon::OutlinedCheck)
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (LocationSeoEventPostIdea $record): void {
                            $record->update(['status' => 'completed', 'completed_at' => now()]);
                            Notification::make()
                                ->title(__('Marked as done'))
                                ->success()
                                ->send();
                        }),
                ]),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereNull('dismissed_at')
            ->whereNotIn('theme', [LocationSeoEventPostIdeaService::THEME_NOT_SUITABLE])
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return ['index' => ListLocationSeoEventPostIdeas::route('/')];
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
        return Filament::getTenant() !== null
            && auth()->user() !== null;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }
}
