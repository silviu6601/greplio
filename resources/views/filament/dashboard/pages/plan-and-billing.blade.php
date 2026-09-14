@php use App\Filament\Dashboard\Pages\PlanAndBilling; @endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section
            :heading="__('Plan and usage')"
            :description="__('Your current plan, included capabilities and usage limits.')"
        >
            <x-filament::button tag="a" :href="PlanAndBilling::planUrl()" color="gray" size="sm">
                {{ __('Open plan and usage') }}
            </x-filament::button>
        </x-filament::section>

        <x-filament::section
            :heading="__('Subscription')"
            :description="__('Change or cancel your subscription.')"
        >
            <x-filament::button tag="a" :href="PlanAndBilling::subscriptionUrl()" color="gray" size="sm">
                {{ __('Open subscription') }}
            </x-filament::button>
        </x-filament::section>

        <x-filament::section
            :heading="__('Payments and invoices')"
            :description="__('Payment history and invoices.')"
        >
            <x-filament::button tag="a" :href="PlanAndBilling::paymentsUrl()" color="gray" size="sm">
                {{ __('Open payments') }}
            </x-filament::button>
        </x-filament::section>

        <x-filament::section
            :heading="__('Orders')"
            :description="__('One-time purchases.')"
        >
            <x-filament::button tag="a" :href="PlanAndBilling::ordersUrl()" color="gray" size="sm">
                {{ __('Open orders') }}
            </x-filament::button>
        </x-filament::section>
    </div>
</x-filament-panels::page>
