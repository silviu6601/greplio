<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Schemas;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Support\Greplio\SafeMetadataFormatter;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class GreplioAlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Alert'))
                    ->schema([
                        TextEntry::make('location.name')
                            ->label(__('Location'))
                            ->placeholder('-'),
                        TextEntry::make('alert_type')
                            ->label(__('Type'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => GreplioAlertType::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => GreplioAlertStatus::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('severity')
                            ->label(__('Severity'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('review.rating')
                            ->label(__('Review Rating'))
                            ->placeholder('-')
                            ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : "{$state}/5"),
                        TextEntry::make('review.reviewer_name')
                            ->label(__('Reviewer'))
                            ->placeholder('-'),
                        TextEntry::make('metadata.risk_level')
                            ->label(__('Risk Level'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (mixed $state): string => self::formatMetadataLabel($state)),
                        TextEntry::make('metadata.risk_score')
                            ->label(__('Risk Score'))
                            ->placeholder('-'),
                        TextEntry::make('metadata.sentiment')
                            ->label(__('Sentiment'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (mixed $state): string => self::formatMetadataLabel($state)),
                        TextEntry::make('metadata.recommended_action')
                            ->label(__('Recommended Action'))
                            ->badge()
                            ->placeholder('-')
                            ->formatStateUsing(fn (mixed $state): string => self::formatMetadataLabel($state)),
                        TextEntry::make('title')
                            ->label(__('Title'))
                            ->columnSpanFull(),
                        TextEntry::make('message')
                            ->label(__('Message'))
                            ->columnSpanFull()
                            ->placeholder('-'),
                        TextEntry::make('custom_key')
                            ->label(__('Custom Key'))
                            ->placeholder('-'),
                        TextEntry::make('created_at')
                            ->label(__('Detected At'))
                            ->dateTime(config('app.datetime_format')),
                        TextEntry::make('resolved_at')
                            ->label(__('Resolved At'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                        TextEntry::make('metadata')
                            ->label(__('Metadata'))
                            ->formatStateUsing(fn (mixed $state): string => self::formatMetadataState($state))
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }

    public static function formatMetadataState(mixed $state): string
    {
        return SafeMetadataFormatter::format($state);
    }

    private static function formatMetadataLabel(mixed $state): string
    {
        if ($state === null || $state === '') {
            return '-';
        }

        if (is_bool($state)) {
            return $state ? __('True') : __('False');
        }

        if (is_scalar($state)) {
            return __(str((string) $state)->headline()->toString());
        }

        return self::formatMetadataState($state);
    }
}
