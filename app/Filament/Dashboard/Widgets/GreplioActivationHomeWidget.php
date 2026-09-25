<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Models\Tenant;
use App\Services\Greplio\Activation\GreplioActivationStateService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

/**
 * Step 41 — the single compact activation experience.
 *
 * Everything shown here is derived from persisted truth by
 * GreplioActivationStateService. Rendering performs zero provider calls, zero
 * AI calls and zero writes; the write actions below only run when the customer
 * clicks them.
 */
class GreplioActivationHomeWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-activation-home';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public ?int $responsiblePersonId = null;

    /**
     * @return array<string, mixed>|null
     */
    public function activation(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null) {
            return null;
        }

        $state = app(GreplioActivationStateService::class)->stateFor($tenant, $user);

        if ($this->responsiblePersonId === null && $state['responsible_person']['resolved'] === false) {
            $this->responsiblePersonId = (int) ($state['responsible_person']['options'][0]['id'] ?? 0) ?: null;
        }

        return $state;
    }

    public function confirmActivation(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null) {
            return;
        }

        $state = app(GreplioActivationStateService::class)->completeActivation($tenant, $user);

        Notification::make()
            ->title($state['is_active']
                ? __("You're up and running")
                : __('Saved'))
            ->success()
            ->send();
    }

    public function saveResponsiblePerson(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null || $this->responsiblePersonId === null) {
            return;
        }

        $state = app(GreplioActivationStateService::class)
            ->assignResponsiblePerson($tenant, $user, (int) $this->responsiblePersonId);

        Notification::make()
            ->title($state['responsible_person']['resolved']
                ? __('Responsible person saved')
                : __('You do not have permission to change this'))
            ->success()
            ->send();
    }

    public function useRecommendedAlertDefaults(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null) {
            return;
        }

        app(GreplioActivationStateService::class)->useRecommendedAlertDefaults($tenant, $user);

        Notification::make()
            ->title(__('Notification preferences configured'))
            ->success()
            ->send();
    }

    public function setupUrl(): string
    {
        return SetupGreplio::getUrl();
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true;
    }
}
