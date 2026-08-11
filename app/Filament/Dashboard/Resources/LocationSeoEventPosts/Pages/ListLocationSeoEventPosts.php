<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPosts\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
use App\Filament\Dashboard\Resources\LocationSeoEventPosts\Widgets\EventPostSummary;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventPostDraftService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListLocationSeoEventPosts extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'location_seo_event_posts';

    protected static string $resource = LocationSeoEventPostResource::class;

    public function getTitle(): string
    {
        return __('Location SEO Event Posts');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Review local event-inspired Google post drafts. Greplio never publishes automatically.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            Action::make('generateMissing')
                ->label(__('Generate missing drafts'))
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('This will generate Brand Voice-aware drafts for Review Queue rows that do not have one yet. Existing drafts will not be overwritten.'))
                ->action(function (): void {
                    $tenantId = Filament::getTenant()?->id;
                    if (! $tenantId) {
                        return;
                    }

                    $opps = LocationSeoEventOpportunity::query()
                        ->where('tenant_id', $tenantId)
                        ->where('is_duplicate_canonical', true)
                        ->whereNotIn('owner_action_v2', ['skip', 'historical'])
                        ->whereDoesntHave('eventPostDraft')
                        ->with(['location', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting'])
                        ->get();

                    $svc = app(LocationSeoEventPostDraftService::class);
                    $generated = 0;
                    $skipped = 0;

                    foreach ($opps as $opp) {
                        $result = $svc->evaluate($opp, $opp->location, $opp->tenant);
                        if ($result['draft_status'] !== LocationSeoEventPostDraftService::STATUS_NOT_SUITABLE) {
                            $svc->persist($tenantId, $opp, $result);
                            $generated++;
                        } else {
                            $skipped++;
                        }
                    }

                    Notification::make()
                        ->title(__('Drafts generated'))
                        ->body(__(':generated generated, :skipped skipped (not suitable)', ['generated' => $generated, 'skipped' => $skipped]))
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            EventPostSummary::class,
        ];
    }
}
