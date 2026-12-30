<?php

namespace App\Filament\Admin\Pages;

use App\Models\AiActivationEvent;
use App\Models\AiExecution;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class AiHistory extends Page
{
    protected string $view = 'filament.admin.pages.ai-history';

    protected static ?string $slug = 'ai-history';

    protected static ?string $navigationLabel = 'AI history';

    protected static ?string $title = 'AI history';

    protected static ?int $navigationSort = 4;

    public string $search = '';

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function executions(): Collection
    {
        $term = '%'.trim($this->search).'%';

        return AiExecution::query()->with('prompt')
            ->when(trim($this->search) !== '', fn ($query) => $query->where(fn ($match) => $match->where('operation', 'like', $term)->orWhere('model', 'like', $term)->orWhere('status', 'like', $term)))
            ->latest('id')->limit(30)->get();
    }

    public function events(): Collection
    {
        return AiActivationEvent::query()->latest('id')->limit(30)->get();
    }
}
