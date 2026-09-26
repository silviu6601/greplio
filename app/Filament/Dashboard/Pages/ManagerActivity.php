<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\Location;
use App\Models\ManagerActivityEntry;
use App\Models\Tenant;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Step 42 — the small secondary activity page behind "What Greplio handled".
 *
 * Read-only and provider/AI free: it renders the persisted, customer-safe
 * factual work log only. No job ids, provider names, model names, fingerprints
 * or stack traces are ever shown.
 */
class ManagerActivity extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation';

    protected static ?int $navigationSort = 95;

    protected string $view = 'filament.dashboard.pages.manager-activity';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null;
    }

    public function getTitle(): string
    {
        return __('What Greplio handled');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('The work Greplio completed or prepared without you logging in. Every line maps to real persisted evidence.');
    }

    public function table(Table $table): Table
    {
        $tenant = Filament::getTenant();

        return $table
            ->query(
                ManagerActivityEntry::query()
                    ->where('tenant_id', $tenant instanceof Tenant ? $tenant->id : 0)
            )
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('When'))
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->placeholder(__('All locations'))
                    ->toggleable(),
                TextColumn::make('canonical_manager')
                    ->label(__('Manager'))
                    ->badge()
                    ->toggleable(),
                TextColumn::make('display_summary')
                    ->label(__('What Greplio did'))
                    ->wrap(),
                TextColumn::make('human_attention_required')
                    ->label(__('State'))
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Needs you') : __('Handled'))
                    ->color(fn (bool $state): string => $state ? 'warning' : 'success'),
            ])
            ->filters([
                Filter::make('period')
                    ->label(__('Period'))
                    ->schema([
                        Select::make('period')
                            ->label(__('Period'))
                            ->options([
                                'today' => __('Today'),
                                '7' => __('7 days'),
                                '30' => __('30 days'),
                            ])
                            ->default('7')
                            ->selectablePlaceholder(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $period = (string) ($data['period'] ?? '7');

                        return match ($period) {
                            'today' => $query->where('occurred_at', '>=', Carbon::now()->startOfDay()),
                            '30' => $query->where('occurred_at', '>=', Carbon::now()->subDays(30)),
                            default => $query->where('occurred_at', '>=', Carbon::now()->subDays(7)),
                        };
                    }),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(function (): array {
                        $tenant = Filament::getTenant();

                        return Location::query()
                            ->where('tenant_id', $tenant instanceof Tenant ? (int) $tenant->id : 0)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    }),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->paginated([25, 50, 100]);
    }
}
