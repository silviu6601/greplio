<?php

namespace App\Filament\Admin\Pages;

use App\Models\ProviderPurchase;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ProviderHistory extends Page
{
    protected string $view = 'filament.admin.pages.provider-history';

    protected static ?string $slug = 'provider-history';

    protected static ?string $navigationLabel = 'Provider operations';

    protected static ?string $title = 'Provider operations';

    protected static ?int $navigationSort = 5;

    public string $search = '';

    public static function getNavigationGroup(): ?string
    {
        return __('Provider');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function rows(): Collection
    {
        $term = '%'.trim($this->search).'%';

        return ProviderPurchase::query()
            ->when(trim($this->search) !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('endpoint', 'like', $term)
                ->orWhere('business', 'like', $term)
                ->orWhere('status', 'like', $term)
                ->orWhere('country_code', 'like', $term)
                ->orWhere('reference', 'like', $term)))
            ->latest('id')
            ->limit(200)
            ->get();
    }
}
