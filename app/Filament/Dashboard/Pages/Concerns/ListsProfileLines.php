<?php

namespace App\Filament\Dashboard\Pages\Concerns;

use App\Filament\Dashboard\Support\TableStandard;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

/** The lines of one profile area, what Google shows beside what is proposed. Decisions stay on the cards. */
trait ListsProfileLines
{
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        $statuses = ['on_google' => [__('On Google'), 'success'], 'proposed' => [__('Proposed'), 'primary'], 'removed' => [__('Would be removed'), 'danger']];

        return TableStandard::rows($table, fn (): Collection => $this->profileLines(), ['line', 'area_label'])
            ->columns([
                TextColumn::make('line')->label(__('Name'))->weight('semibold')->wrap()->sortable(),
                TextColumn::make('area_label')->label(__('Type'))->sortable(),
                TextColumn::make('status')->label(__('Status'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $statuses[$state][0])->color(fn (string $state): string => $statuses[$state][1]),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(collect($statuses)->map(fn (array $s): string => $s[0])->all()),
            ])
            ->recordActions([
                Action::make('change')->label(__('Edit list'))->icon('heroicon-o-pencil-square')->link()
                    ->visible(fn (array $record): bool => $record['can_edit'] && $this->canManageLocation($this->selectedLocation()))
                    ->action(fn (array $record) => $this->edit($record['area'])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('Nothing to list yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('Google reports nothing here, and nothing is proposed.')));
    }

    /** @return Collection<string, array<string, mixed>> */
    private function profileLines(): Collection
    {
        return $this->cards()->flatMap(function (array $card): array {
            $row = fn (string $line, string $status): array => [
                'line' => $line, 'status' => $status, 'area' => $card['key'], 'area_label' => __($card['label']), 'can_edit' => (bool) $card['can_edit'],
            ];

            return [
                ...array_map(fn (string $line): array => $row($line, in_array($line, $card['removes'], true) ? 'removed' : 'on_google'), $card['current']),
                ...array_map(fn (string $line): array => $row($line, 'proposed'), array_values(array_diff($card['proposed'], $card['current']))),
            ];
        })->keyBy(fn (array $row): string => md5($row['area'].'|'.$row['status'].'|'.$row['line']));
    }
}
