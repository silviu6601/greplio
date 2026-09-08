<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\SalesDemo;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Services\Greplio\Activation\GreplioActivationJourneyService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GreplioGettingStartedWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-getting-started-widget';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    /**
     * @return array{steps: array<int, array<string, mixed>>, completed: int, total: int, percent: int, next_label: string, next_action_label: string, next_action_url: ?string, role_notice: ?string, complete: bool}|null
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
        $roleNotice = null;

        if (! $items->has('google_profile')) {
            $roleNotice = __('Ask an owner or admin to add a location.');
            $steps = $items
                ->values()
                ->map(fn (array $item, int $index): array => [
                    'number' => $index + 1,
                    'label' => $item['title'],
                    'next_label' => $item['title'],
                    'helper' => $item['description'],
                    'icon' => 'heroicon-o-clipboard-document-check',
                    'optional' => (bool) $item['skippable'],
                    'completed' => (bool) $item['completed'],
                    'current' => false,
                    'action_url' => $item['action_url'],
                    'action_label' => $item['action_label'],
                ])
                ->all();
        } else {
            $reviewRequests = $items->get('review_request_readiness');
            $teamSetup = $items->get('invite_team_member');

            $steps = [
                $this->step(1, __('Add Location'), __('Add Location'), __('Add the location Greplio should monitor.'), 'heroicon-o-link', $items->get('google_profile')),
                $this->step(2, __('Confirm location'), __('Confirm location details'), __('Check review link, timezone, and profile details.'), 'heroicon-o-map-pin', $items->get('confirm_location')),
                $this->step(3, __('Choose business type'), __('Choose business type'), __('Use safer templates and suggestions.'), 'heroicon-o-tag', $items->get('industry_setup')),
                $this->step(4, __('Set Brand Voice'), __('Set Brand Voice'), __('Keep AI drafts consistent.'), 'heroicon-o-chat-bubble-left-right', $items->get('brand_voice')),
                $this->step(5, __('Create QR assets'), __('Create QR assets'), __('Help staff ask for honest feedback.'), 'heroicon-o-qr-code', $items->get('qr_review_assets')),
                [
                    'number' => 6,
                    'label' => __('Configure requests/team'),
                    'next_label' => __('Configure requests/team'),
                    'helper' => __('Prepare compliant follow-up workflows.'),
                    'icon' => 'heroicon-o-envelope',
                    'optional' => true,
                    'completed' => (bool) ($reviewRequests['completed'] ?? false) && (bool) ($teamSetup['completed'] ?? false),
                    'current' => false,
                    'action_url' => $reviewRequests['action_url'] ?? $teamSetup['action_url'] ?? null,
                    'action_label' => $reviewRequests['action_label'] ?? $teamSetup['action_label'] ?? __('Open setup guide'),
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
        $nextActionUrl = $next['action_url'] ?? null;

        return [
            'steps' => $steps,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next_label' => $next['next_label'] ?? __('Setup complete. Review your dashboard, tasks, and reports.'),
            'next_action_label' => $nextActionUrl === null ? __('Open setup guide') : ($next['action_label'] ?? __('Open setup guide')),
            'next_action_url' => $nextActionUrl,
            'role_notice' => $roleNotice,
            'complete' => $total > 0 && $completed === $total,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $item
     * @return array{number: int, label: string, next_label: string, helper: string, icon: string, optional: bool, completed: bool, current: bool, action_url: ?string, action_label: string}
     */
    private function step(int $number, string $label, string $nextLabel, string $helper, string $icon, ?array $item): array
    {
        return [
            'number' => $number,
            'label' => $label,
            'next_label' => $nextLabel,
            'helper' => $helper,
            'icon' => $icon,
            'optional' => (bool) ($item['skippable'] ?? false),
            'completed' => (bool) ($item['completed'] ?? false),
            'current' => false,
            'action_url' => $item['action_url'] ?? null,
            'action_label' => $item['action_label'] ?? __('Open setup guide'),
        ];
    }

    public function setupUrl(): string
    {
        return SetupGreplio::getUrl();
    }

    /**
     * Step 21A — GET GREPLIO WORKING journey card for owner users.
     *
     * @return array<string, mixed>|null
     */
    public function activationJourney(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return null;
        }

        $checklist = app(GreplioOnboardingChecklistService::class);
        if (! $checklist->canViewChecklist($tenant, $user) || ! $checklist->isOwnerSetupUser($tenant, $user)) {
            return null;
        }

        $journey = app(GreplioActivationJourneyService::class)->journeyFor($tenant, $user);

        return ($journey['available'] ?? false) && ! ($journey['is_demo'] ?? false)
            ? $journey
            : null;
    }

    public function salesDemoUrl(): string
    {
        return SalesDemo::getUrl();
    }

    public function primarySetupUrl(?array $summary): string
    {
        $url = $summary['next_action_url'] ?? null;

        return is_string($url) && trim($url) !== ''
            ? $url
            : $this->setupUrl();
    }

    public function primarySetupLabel(?array $summary): string
    {
        $label = $summary['next_action_label'] ?? null;

        return is_string($label) && trim($label) !== ''
            ? $label
            : __('Open setup guide');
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
