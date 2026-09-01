<?php

namespace App\Filament\Agency\Pages;

use App\Constants\AgencyAuditEventType;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\AgencyRelationshipService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 16A — agency branding + custom domain status.
 */
class AgencySettings extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaintBrush;

    protected static string|UnitEnum|null $navigationGroup = 'Agency Management';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.agency.pages.agency-settings';

    public ?string $logoPath = null;

    public ?string $reportHeader = null;

    public ?string $reportFooter = null;

    public ?string $contactEmail = null;

    public ?string $accentColor = null;

    public static function getNavigationLabel(): string
    {
        return __('Branding');
    }

    public function getTitle(): string
    {
        return __('Agency Branding');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Client-ready report branding. Custom domains are deferred; provider consent and legal identity are never hidden.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;

        return $agency !== null && app(AgencyAccessService::class)->isOwner($user, $agency);
    }

    public function mount(): void
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        if ($agency === null) {
            return;
        }

        $this->logoPath = $agency->logo_path;
        $this->reportHeader = $agency->report_header;
        $this->reportFooter = $agency->report_footer;
        $this->contactEmail = $agency->contact_email;
        $this->accentColor = $agency->accent_color;
    }

    public function saveBrandingAction(): Action
    {
        return Action::make('saveBranding')
            ->label(__('Save branding'))
            ->action(function (): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null) {
                    return;
                }

                $agency->update([
                    'logo_path' => $this->logoPath !== '' ? $this->logoPath : null,
                    'report_header' => $this->reportHeader !== '' ? $this->reportHeader : null,
                    'report_footer' => $this->reportFooter !== '' ? $this->reportFooter : null,
                    'contact_email' => $this->contactEmail !== '' ? $this->contactEmail : null,
                    'accent_color' => $this->accentColor !== '' ? $this->accentColor : null,
                ]);
                app(AgencyRelationshipService::class)->recordAudit($agency, $user, AgencyAuditEventType::BRANDING_CHANGED, 'agency', $agency->id);
                Notification::make()->title(__('Branding saved.'))->success()->send();
            });
    }

    public function customDomainStatus(): array
    {
        return [
            'supported' => false,
            'status' => 'deferred',
            'reason' => 'No existing custom-domain/tenant-routing infrastructure; DNS/certificate/tenant routing work is out of scope for V1.',
        ];
    }
}
