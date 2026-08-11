<?php

namespace App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages;

use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\StaffWorkingSchedule;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListStaffWorkingSchedules extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'staff_working_schedules';

    protected static string $resource = StaffWorkingScheduleResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Define when each staff member normally works. Schedules are saved for future notification timing — notifications are not yet delayed by schedules.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Add Schedule'))
                ->modalHeading(__('Add Staff Schedule'))
                ->form($this->scheduleForm())
                ->mutateFormDataUsing(fn (array $data): array => $this->withTenant($data)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->tenantQuery())
            ->columns([
                TextColumn::make('user.name')
                    ->label(__('Staff Member'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('timezone')
                    ->label(__('Timezone'))
                    ->placeholder(__('Default'))
                    ->sortable(),
                IconColumn::make('enabled')
                    ->label(__('Active'))
                    ->boolean(),
                TextColumn::make('enabledDayNames')
                    ->label(__('Working Days'))
                    ->state(fn (StaffWorkingSchedule $record): string => $record->isConfigured()
                        ? collect($record->enabledDayNames())->map(fn (string $d) => __($d))->implode(', ')
                        : __('Not configured')),
            ])
            ->actions([
                EditAction::make()
                    ->modalHeading(fn (StaffWorkingSchedule $record): string => __('Edit Schedule — :name', ['name' => $record->user?->name ?? '']))
                    ->form($this->scheduleForm()),
                DeleteAction::make()
                    ->label(__('Remove Schedule')),
            ])
            ->defaultSort('user_id');
    }

    protected function scheduleForm(): array
    {
        return [
            Select::make('user_id')
                ->label(__('Staff Member'))
                ->options(fn (): array => $this->tenantUserOptions())
                ->searchable()
                ->preload()
                ->required()
                ->unique(
                    table: 'staff_working_schedules',
                    column: 'user_id',
                    ignorable: fn ($context) => $context === 'edit' ? request()->route('record') : null,
                ),
            Section::make(__('Schedule'))
                ->description(__('Use this to describe when this staff member normally works. Greplio can use it later to avoid sending task notifications outside working hours.'))
                ->schema([
                    Select::make('timezone')
                        ->label(__('Timezone'))
                        ->options(fn (): array => collect(\DateTimeZone::listIdentifiers())->mapWithKeys(fn (string $tz): array => [$tz => $tz])->toArray())
                        ->searchable()
                        ->nullable()
                        ->hint(__('Defaults to app timezone if left empty.')),
                    Grid::make(2)->schema(
                        collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])->map(
                            fn (string $day): Grid => Grid::make(3)->schema([
                                Checkbox::make("{$day}_enabled")
                                    ->label(__(ucfirst($day)))
                                    ->live(),
                                TimePicker::make("{$day}_start_time")
                                    ->label(__('Start'))
                                    ->visible(fn ($get) => $get("{$day}_enabled")),
                                TimePicker::make("{$day}_end_time")
                                    ->label(__('End'))
                                    ->visible(fn ($get) => $get("{$day}_enabled")),
                            ])->columnSpan(1),
                        )->toArray()
                    ),
                ]),
            Section::make(__('Notes'))
                ->schema([
                    Textarea::make('notes')
                        ->label(__('Notes'))
                        ->nullable()
                        ->rows(2),
                ]),
        ];
    }

    /** @return array<int|string, string> */
    protected function tenantUserOptions(): array
    {
        return User::query()
            ->whereHas('tenants', fn (Builder $q) => $q->where('tenant_id', Filament::getTenant()?->id))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->toArray();
    }

    protected function tenantQuery(): Builder
    {
        return StaffWorkingSchedule::query()
            ->where('tenant_id', Filament::getTenant()?->id)
            ->with('user');
    }

    protected function withTenant(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()?->id;

        return $data;
    }
}
