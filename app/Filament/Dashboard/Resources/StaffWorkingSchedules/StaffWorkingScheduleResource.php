<?php

namespace App\Filament\Dashboard\Resources\StaffWorkingSchedules;

use App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages\ListStaffWorkingSchedules;
use App\Models\StaffWorkingSchedule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;

class StaffWorkingScheduleResource extends Resource
{
    protected static ?string $model = StaffWorkingSchedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 20;

    public static function getPages(): array
    {
        return [
            'index' => ListStaffWorkingSchedules::route('/'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Operations');
    }

    public static function getNavigationLabel(): string
    {
        return __('Staff Schedules');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Staff Working Schedules');
    }

    public static function getModelLabel(): string
    {
        return __('Staff Schedule');
    }
}
