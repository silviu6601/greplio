<?php

namespace App\Filament\Dashboard\Support;

use App\Models\Location;
use App\Services\Greplio\LocationDisplayTruthService;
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
        $display = app(LocationDisplayTruthService::class)->display($location);
        $name = (string) ($display['name'] ?: __('Unknown location'));
        $locality = (string) ($display['locality'] ?? '');

        $html = '<div class="min-w-0 max-w-[16rem]">';
        $html .= '<div class="line-clamp-1 min-w-0 whitespace-normal break-words font-medium text-gray-950 dark:text-white">'.e($name).'</div>';

        if (filled($locality)) {
            $escapedLocality = e($locality);
            // The area line is compressed away on tablet widths (md) so the
            // review, the suggested reply and the row action keep their space.
            $html .= '<div class="truncate text-xs text-gray-500 dark:text-gray-400 md:hidden lg:block" tabindex="0" title="'.$escapedLocality.'" aria-label="'.e(__('Location area: :area', ['area' => $locality])).'">'.$escapedLocality.'</div>';
        }

        $html .= '</div>';

        return new HtmlString($html);
    }

    public static function locality(?Location $location): string
    {
        return app(LocationDisplayTruthService::class)->locality($location);
    }
}
