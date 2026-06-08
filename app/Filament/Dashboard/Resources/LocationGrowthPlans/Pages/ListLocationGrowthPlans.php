<?php

namespace App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages;

use App\Constants\LocationStatus;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListLocationGrowthPlans extends ListRecords
{
    protected static string $resource = LocationGrowthPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Create Growth Plan')),
            Action::make('createDefaultPlans')
                ->label(__('Create default plan for all active locations'))
                ->icon('heroicon-o-plus-circle')
                ->requiresConfirmation()
                ->action(function (): void {
                    $created = 0;
                    $skipped = 0;

                    Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->where('status', LocationStatus::ACTIVE)
                        ->orderBy('id')
                        ->each(function (Location $location) use (&$created, &$skipped): void {
                            $plan = LocationGrowthPlan::query()->firstOrCreate([
                                'tenant_id' => $location->tenant_id,
                                'location_id' => $location->id,
                            ], [
                                'planned_services' => [],
                                'planned_products' => [],
                                'planned_offers' => [],
                                'planned_events' => [],
                            ]);

                            $plan->wasRecentlyCreated ? $created++ : $skipped++;
                        });

                    Notification::make()
                        ->success()
                        ->title(__('Blank growth plans created'))
                        ->body(__('Created :created blank plans. Skipped :skipped existing plans. Add only real approved offers/events/services.', [
                            'created' => $created,
                            'skipped' => $skipped,
                        ]))
                        ->send();
                }),
        ];
    }
}
