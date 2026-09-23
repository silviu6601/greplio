<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Invitation;
use App\Models\User;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 24H.3 — one customer-facing Members destination over the canonical
 * SaaSykit identity screens (users + invitations). No identity rewrite.
 */
class Members extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'Team';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.members';

    public static function getNavigationLabel(): string
    {
        return __('Members');
    }

    public function getTitle(): string
    {
        return __('Members');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('People who can access this workspace and what they are responsible for.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inviteMember')
                ->label(__('Invite member'))
                ->icon(Heroicon::OutlinedEnvelope)
                ->visible(fn (): bool => self::canInvite())
                ->url(fn (): string => self::inviteUrl()),
        ];
    }

    public function memberCount(): int
    {
        $tenantId = Filament::getTenant()?->getKey();

        if ($tenantId === null) {
            return 0;
        }

        return User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenantId))
            ->count();
    }

    public function pendingInvitationCount(): int
    {
        return $this->invitationCount('active');
    }

    public function expiredInvitationCount(): int
    {
        return $this->invitationCount('expired');
    }

    /**
     * An expired link is no longer an invitation the customer can act on, so the
     * members screen counts live invitations and expired ones separately.
     */
    private function invitationCount(string $state): int
    {
        $tenantId = Filament::getTenant()?->getKey();

        if ($tenantId === null) {
            return 0;
        }

        $query = Invitation::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending');

        return $state === 'expired'
            ? $query->where('expires_at', '<=', now())->count()
            : $query->where('expires_at', '>', now())->count();
    }

    /** Members are managed with the workspace role screen, which stays permission gated. */
    public static function canManageMembers(): bool
    {
        return Users::canAccess();
    }

    public static function membersUrl(): string
    {
        return Users::getUrl([], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function invitationsUrl(): string
    {
        return InvitationResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function inviteUrl(): string
    {
        return InvitationResource::getUrl('create', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function canInvite(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        );
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
