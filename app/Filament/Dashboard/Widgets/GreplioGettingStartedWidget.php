<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GreplioGettingStartedWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-getting-started-widget';

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    /**
     * @return array{steps: array<int, array{number: int, label: string, completed: bool, current: bool}>, completed: int, total: int, percent: int, next_label: string}|null
     */
    public function setupSummary(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return null;
        }

        $items = collect($service->checklistForTenant($tenant, $user))->keyBy('key');

        if (! $items->has('google_profile')) {
            $steps = $items
                ->values()
                ->map(fn (array $item, int $index): array => [
                    'number' => $index + 1,
                    'label' => $item['title'],
                    'completed' => (bool) $item['completed'],
                    'current' => false,
                ])
                ->all();
        } else {
            $reviewRequests = $items->get('review_request_readiness');
            $teamSetup = $items->get('invite_team_member');

            $steps = [
                $this->step(1, __('Connect Google Business Profile'), $items->get('google_profile')),
                $this->step(2, __('Confirm location details'), $items->get('confirm_location')),
                $this->step(3, __('Choose industry'), $items->get('industry_setup')),
                $this->step(4, __('Set brand voice'), $items->get('brand_voice')),
                $this->step(5, __('Create QR review assets'), $items->get('qr_review_assets')),
                [
                    'number' => 6,
                    'label' => __('Configure review requests and team setup'),
                    'completed' => (bool) ($reviewRequests['completed'] ?? false) && (bool) ($teamSetup['completed'] ?? false),
                    'current' => false,
                ],
            ];
        }

        $currentIndex = collect($steps)->search(fn (array $step): bool => ! $step['completed']);

        if ($currentIndex !== false) {
            $steps[$currentIndex]['current'] = true;
        }

        $total = count($steps);
        $completed = collect($steps)->where('completed', true)->count();
        $next = collect($steps)->firstWhere('completed', false);

        return [
            'steps' => $steps,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next_label' => $next['label'] ?? __('Setup complete. Review your dashboard, tasks, and reports.'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $item
     * @return array{number: int, label: string, completed: bool, current: bool}
     */
    private function step(int $number, string $label, ?array $item): array
    {
        return [
            'number' => $number,
            'label' => $label,
            'completed' => (bool) ($item['completed'] ?? false),
            'current' => false,
        ];
    }

    public function setupUrl(): string
    {
        return SetupGreplio::getUrl();
    }

    public function documentationUrl(): string
    {
        return GreplioDocumentation::getUrl();
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
