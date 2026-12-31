<?php

namespace App\Filament\Dashboard\Pages\Location;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

class BusinessProfile extends ProfileAreaPage
{
    protected const AREAS_SHOWN = ['description', 'regular_hours', 'special_hours', 'phone', 'website', 'links', 'address', 'service_area', 'attributes', 'accessibility'];

    protected static ?string $slug = 'locations/{location}/business-profile';

    public function getTitle(): string
    {
        return __('Business Profile');
    }

    public function getSubheading(): ?string
    {
        return __('The details customers see before they call, visit or book.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('search_language')
                ->label(__('Search language'))
                ->icon('heroicon-o-language')
                ->visible(fn (): bool => $this->canManageLocation($this->selectedLocation()))
                ->form([
                    Select::make('language')
                        ->label(__('Customer search language'))
                        ->helperText(__('Used for keyword research and measurements. It does not change your dashboard language.'))
                        ->options([
                            'ro' => 'Română', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français',
                            'es' => 'Español', 'it' => 'Italiano', 'pt' => 'Português', 'nl' => 'Nederlands',
                            'pl' => 'Polski', 'hu' => 'Magyar', 'bg' => 'Български', 'cs' => 'Čeština',
                        ])
                        ->default(fn (): ?string => $this->selectedLocation()->search_language)
                        ->required(),
                ])
                ->fillForm(fn (): array => ['language' => $this->selectedLocation()->search_language])
                ->action(function (array $data): void {
                    $location = $this->selectedLocation();
                    abort_unless($this->canManageLocation($location), 403);
                    $location->forceFill(['search_language' => $data['language']])->save();
                    Notification::make()->title(__('Search language saved.'))->success()->send();
                }),
        ];
    }
}
