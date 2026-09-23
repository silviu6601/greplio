<?php

namespace App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages;

use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\StaffWorkingSchedule;
use App\Models\User;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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
        return $this->subheadingWithHelp(__('Set when each team member normally works. Greplio uses these hours when it sends that person location alerts.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Add Schedule'))
                ->modalHeading(__('Add working hours'))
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
                        ? implode(', ', $record->enabledDayNamesLabel())
                        : __('Not configured')),
                TextColumn::make('working_hours')
                    ->label(__('Hours'))
                    ->state(fn (StaffWorkingSchedule $record): string => $record->hasIncompleteDays()
                        ? __('Incomplete schedule').' — '.__('Set hours for :days.', ['days' => implode(', ', $record->invalidDayNamesLabel())])
                        : $record->workingHoursSummary())
                    ->color(fn (StaffWorkingSchedule $record): string => $record->hasIncompleteDays() ? 'warning' : 'gray')
                    ->wrap(),
                TextColumn::make('schedule_state')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (StaffWorkingSchedule $record): string => self::stateLabel($record))
                    ->color(fn (StaffWorkingSchedule $record): string => self::stateColor($record)),
            ])
            ->actions([
                EditAction::make()
                    ->label(fn (StaffWorkingSchedule $record): string => $record->hasIncompleteDays() ? __('Fix schedule') : __('Edit'))
                    ->modalHeading(fn (StaffWorkingSchedule $record): string => __('Working hours — :name', ['name' => $record->user?->name ?? '']))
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
                    ignorable: fn ($record) => $record,
                ),
            Section::make(__('Schedule'))
                ->description(__('Used for team planning and to time location alerts sent to this person. Workspace admins, tenant-wide alerts and critical alerts are never restricted. Leave Active off to pause the schedule without deleting it.'))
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
                                    ->seconds(false)
                                    ->required(fn (Get $get): bool => (bool) $get("{$day}_enabled"))
                                    ->visible(fn ($get) => $get("{$day}_enabled")),
                                TimePicker::make("{$day}_end_time")
                                    ->label(__('End'))
                                    ->seconds(false)
                                    ->required(fn (Get $get): bool => (bool) $get("{$day}_enabled"))
                                    ->rules([
                                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($day, $get): void {
                                            $start = $get("{$day}_start_time");

                                            if (blank($start) || blank($value)) {
                                                return;
                                            }

                                            if (strtotime((string) $value) - strtotime((string) $start) < StaffWorkingSchedule::MINIMUM_WINDOW_SECONDS) {
                                                $fail(__('The end time must be later than the start time for :day.', ['day' => __(ucfirst($day))]));
                                            }
                                        },
                                    ])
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

    private static function stateLabel(StaffWorkingSchedule $record): string
    {
        if (! $record->enabled) {
            return (string) __('Inactive');
        }

        if (! $record->isConfigured()) {
            return (string) __('Not configured');
        }

        return $record->hasIncompleteDays() ? (string) __('Incomplete') : (string) __('Active');
    }

    private static function stateColor(StaffWorkingSchedule $record): string
    {
        if (! $record->enabled || ! $record->isConfigured()) {
            return 'gray';
        }

        return $record->hasIncompleteDays() ? 'warning' : 'success';
    }
}
