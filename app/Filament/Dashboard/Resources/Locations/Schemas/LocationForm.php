<?php

namespace App\Filament\Dashboard\Resources\Locations\Schemas;

use App\Constants\LocationStatus;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

class LocationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Location Details'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('Name'))
                                    ->required()
                                    ->maxLength(255)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Set $set, ?string $state) => $set('slug', Str::slug($state ?? ''))),
                                TextInput::make('slug')
                                    ->label(__('Slug'))
                                    ->required()
                                    ->maxLength(255)
                                    ->rules(['alpha_dash'])
                                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule) {
                                        return $rule->where('tenant_id', Filament::getTenant()->id);
                                    }),
                                Select::make('status')
                                    ->label(__('Status'))
                                    ->options([
                                        LocationStatus::ACTIVE => __('Active'),
                                        LocationStatus::INACTIVE => __('Inactive'),
                                        LocationStatus::ARCHIVED => __('Archived'),
                                    ])
                                    ->default(LocationStatus::ACTIVE)
                                    ->required(),
                                TextInput::make('region')
                                    ->label(__('Region'))
                                    ->maxLength(255),
                                TextInput::make('phone')
                                    ->label(__('Phone'))
                                    ->tel()
                                    ->maxLength(255),
                                TextInput::make('website_url')
                                    ->label(__('Website URL'))
                                    ->url()
                                    ->maxLength(255),
                                TextInput::make('timezone')
                                    ->label(__('Timezone'))
                                    ->maxLength(255),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Address'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('address_line_1')
                                    ->label(__('Address Line 1'))
                                    ->maxLength(255),
                                TextInput::make('address_line_2')
                                    ->label(__('Address Line 2'))
                                    ->maxLength(255),
                                TextInput::make('formatted_address')
                                    ->label(__('Formatted Address'))
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                TextInput::make('city')
                                    ->label(__('City'))
                                    ->maxLength(255),
                                TextInput::make('state')
                                    ->label(__('State'))
                                    ->maxLength(255),
                                TextInput::make('postal_code')
                                    ->label(__('Postal Code'))
                                    ->maxLength(255),
                                TextInput::make('country')
                                    ->label(__('Country'))
                                    ->maxLength(2),
                                TextInput::make('latitude')
                                    ->label(__('Latitude'))
                                    ->numeric(),
                                TextInput::make('longitude')
                                    ->label(__('Longitude'))
                                    ->numeric(),
                                TextInput::make('google_maps_url')
                                    ->label(__('Google Maps URL'))
                                    ->url()
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
