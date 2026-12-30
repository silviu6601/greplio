<?php

namespace App\Filament\Admin\Pages;

use App\Services\AiBrain\AiProviderInventory;
use App\Services\AiBrain\AiTaskCatalogue;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class AiProviders extends Page
{
    protected string $view = 'filament.admin.pages.ai-providers';

    protected static ?string $slug = 'ai-providers';

    protected static ?string $navigationLabel = 'AI providers & models';

    protected static ?string $title = 'AI providers & models';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Keys stay in the server configuration and are never shown here.');
    }

    public function providers(): array
    {
        return app(AiProviderInventory::class)->providers();
    }

    /** @return array<string, array<int, string>> "provider / model" => tasks in use running on it */
    public function usage(): array
    {
        return collect(app(AiTaskCatalogue::class)->rows())->where('status', 'live')->groupBy('effective')
            ->map(fn ($rows): array => $rows->pluck('name')->unique()->values()->all())->all();
    }

    public function testProvider(string $provider): void
    {
        abort_unless(auth()->user()?->isAdmin() && array_key_exists($provider, $this->providers()), 403);
        $result = app(AiProviderInventory::class)->test($provider);
        Notification::make()->title($result['ok'] ? __('Connected') : __('Connection failed: :status', ['status' => $result['status'] ?? __('not configured')]))
            ->{$result['ok'] ? 'success' : 'danger'}()->send();
    }
}
