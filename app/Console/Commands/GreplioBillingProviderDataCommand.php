<?php

namespace App\Console\Commands;

use App\Constants\PaymentProviderConstants;
use App\Constants\PaymentProviderPlanPriceType;
use App\Models\Currency;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlanPricePaymentProviderData;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

#[Signature('greplio:billing-provider-data {--plan= : Greplio tier or plan slug/name} {--provider=lemon-squeezy : Payment provider slug} {--variant= : Provider variant id to attach to the selected monthly USD plan price}')]
#[Description('Attach or report Greplio billing provider data for monthly USD plan prices without exposing secrets.')]
class GreplioBillingProviderDataCommand extends Command
{
    public function handle(): int
    {
        $provider = PaymentProvider::query()
            ->where('slug', (string) $this->option('provider'))
            ->first();

        if ($provider === null) {
            $this->error('Payment provider was not found.');

            return self::FAILURE;
        }

        if ($provider->slug !== PaymentProviderConstants::LEMON_SQUEEZY_SLUG) {
            $this->error('Only Lemon Squeezy plan price provider data is supported by this helper.');

            return self::FAILURE;
        }

        $plans = $this->plans();

        if ($plans->isEmpty()) {
            $this->warn('No matching Greplio plans found.');

            return self::SUCCESS;
        }

        foreach ($plans as $plan) {
            $planPrice = $this->monthlyUsdPlanPrice($plan);

            if ($planPrice === null) {
                $this->line($plan->name.' | price: missing | provider: '.$provider->slug.' | configured: no');

                continue;
            }

            if (filled($this->option('variant'))) {
                PlanPricePaymentProviderData::query()->updateOrCreate(
                    [
                        'plan_price_id' => $planPrice->id,
                        'payment_provider_id' => $provider->id,
                        'type' => PaymentProviderPlanPriceType::MAIN_PRICE->value,
                    ],
                    [
                        'payment_provider_price_id' => (string) $this->option('variant'),
                    ],
                );
            }

            $configured = PlanPricePaymentProviderData::query()
                ->where('plan_price_id', $planPrice->id)
                ->where('payment_provider_id', $provider->id)
                ->whereNotNull('payment_provider_price_id')
                ->exists();

            $this->line($plan->name.' | price: '.$planPrice->id.' | provider: '.$provider->slug.' | configured: '.($configured ? 'yes' : 'no'));
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Plan>
     */
    private function plans(): Collection
    {
        $plan = $this->option('plan');

        return Plan::query()
            ->with(['interval', 'prices.currency'])
            ->whereHas('product', function (Builder $query): void {
                $query->where('name', 'like', '%Greplio%')
                    ->orWhere('slug', 'like', '%greplio%');
            })
            ->when(filled($plan), function (Builder $query) use ($plan): void {
                $query->where(function (Builder $query) use ($plan): void {
                    $query->where('name', 'like', '%'.$plan.'%')
                        ->orWhere('slug', 'like', '%'.$plan.'%');
                });
            })
            ->orderBy('id')
            ->get();
    }

    private function monthlyUsdPlanPrice(Plan $plan): ?PlanPrice
    {
        if (($plan->interval?->slug !== 'month') || (int) $plan->interval_count !== 1) {
            return null;
        }

        $usd = Currency::query()->where('code', 'USD')->first();

        if ($usd === null) {
            return null;
        }

        return $plan->prices->firstWhere('currency_id', $usd->id);
    }
}
