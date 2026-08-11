<?php

namespace App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages;

use App\Constants\LocationStatus;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListLocationGrowthPlans extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'location_growth_plans';

    protected static string $resource = LocationGrowthPlanResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Turn review, profile, and SEO opportunities into a simple action plan.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            CreateAction::make()
                ->label(__('Create Growth Plan')),
            Action::make('createDefaultPlans')
                ->label(__('Create default plan for all active locations'))
                ->icon('heroicon-o-plus-circle')
                ->requiresConfirmation()
                ->action(function (): void {
                    $created = 0;
                    $skipped = 0;

                    LocationScopedDashboardResource::locations()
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
