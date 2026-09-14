<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 24H.3 — one account destination over canonical SaaSykit billing.
 * The subscription/payment/order lifecycle is untouched.
 */
class PlanAndBilling extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|\UnitEnum|null $navigationGroup = 'Account';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.plan-and-billing';

    public static function getNavigationLabel(): string
    {
        return __('Plan & Billing');
    }

    public function getTitle(): string
    {
        return __('Plan & Billing');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Your plan, usage, subscription, payments and orders.'));
    }

    public static function planUrl(): string
    {
        return PlanAndUsage::getUrl([], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function subscriptionUrl(): string
    {
        return SubscriptionResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function paymentsUrl(): string
    {
        return TransactionResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function ordersUrl(): string
    {
        return OrderResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
