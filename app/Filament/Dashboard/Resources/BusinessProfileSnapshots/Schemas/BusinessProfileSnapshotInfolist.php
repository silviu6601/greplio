<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Schemas;

use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BusinessProfileSnapshotInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Profile'))
                    ->schema([
                        TextEntry::make('location.name')
                            ->label(__('Location')),
                        TextEntry::make('business_name')
                            ->label(__('Business Name')),
                        TextEntry::make('provider_slug')
                            ->label(__('Provider'))
                            ->badge(),
                        TextEntry::make('rating')
                            ->label(__('Rating')),
                        TextEntry::make('review_count')
                            ->label(__('Review Count')),
                        TextEntry::make('total_photos')
                            ->label(__('Photos')),
                        TextEntry::make('primary_category')
                            ->label(__('Primary Category')),
                        TextEntry::make('additional_categories')
                            ->label(__('Additional Categories'))
                            ->formatStateUsing(fn (?array $state): string => $state === null ? '-' : implode(', ', $state)),
                        TextEntry::make('address')
                            ->label(__('Address'))
                            ->columnSpanFull(),
                        TextEntry::make('phone')
                            ->label(__('Phone')),
                        TextEntry::make('website')
                            ->label(__('Website')),
                        TextEntry::make('domain')
                            ->label(__('Domain')),
                        IconEntry::make('is_claimed')
                            ->label(__('Claimed'))
                            ->boolean(),
                        TextEntry::make('latitude')
                            ->label(__('Latitude')),
                        TextEntry::make('longitude')
                            ->label(__('Longitude')),
                        TextEntry::make('description')
                            ->label(__('Description'))
                            ->columnSpanFull(),
                        TextEntry::make('main_image_url')
                            ->label(__('Main Image'))
                            ->columnSpanFull(),
                        TextEntry::make('synced_at')
                            ->label(__('Synced At'))
                            ->dateTime(config('app.datetime_format')),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
