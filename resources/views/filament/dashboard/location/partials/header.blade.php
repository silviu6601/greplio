@php($current = app(\App\Services\LocationContext::class)->current(auth()->user(), filament()->getTenant()))

@include('filament.dashboard.location.partials.selector', ['id' => 'business-list', 'class' => 'hidden md:block w-72'])

@if ($current)
    @livewire(\App\Livewire\AttentionBell::class, ['locationId' => $current->id], key('attention-'.$current->id))
@endif
