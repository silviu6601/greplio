<?php

namespace App\Filament\Dashboard\Support;

use App\Models\Location;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class ReviewManagementLocationColumn
{
    public static function make(string $name = 'location.name'): TextColumn
    {
        return TextColumn::make($name)
            ->label(__('Location'))
            ->tooltip(__('The monitored location this item belongs to.'))
            ->formatStateUsing(fn (Model $record): HtmlString => self::render($record->location ?? null))
            ->searchable()
            ->sortable();
    }

    public static function render(?Location $location): HtmlString
    {
        $name = (string) ($location?->name ?: __('Unknown location'));
        $locality = self::locality($location);

        $html = '<div class="min-w-0 max-w-[16rem]">';
        $html .= '<div class="truncate font-medium text-gray-950 dark:text-white">'.e($name).'</div>';

        if (filled($locality)) {
            $escapedLocality = e($locality);
            $html .= '<div class="truncate text-xs text-gray-500 dark:text-gray-400" tabindex="0" title="'.$escapedLocality.'" aria-label="'.e(__('Location area: :area', ['area' => $locality])).'">'.$escapedLocality.'</div>';
        }

        $html .= '</div>';

        return new HtmlString($html);
    }

    public static function locality(?Location $location): string
    {
        if ($location === null) {
            return '';
        }

        return collect([
            $location->city,
            $location->postal_code,
        ])
            ->filter(fn (?string $part): bool => filled($part))
            ->unique()
            ->implode(' ');
    }
}
