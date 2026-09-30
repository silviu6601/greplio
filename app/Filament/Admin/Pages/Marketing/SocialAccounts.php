<?php

namespace App\Filament\Admin\Pages\Marketing;

use App\Constants\MarketingPlatform;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;

/**
 * Admin → Marketing → Social accounts.
 *
 * bundle.social owns OAuth and tokens. Greplio stores only display metadata,
 * remote ids and publish toggles — never access tokens.
 */
class SocialAccounts extends Page
{
    protected string $view = 'filament.admin.pages.marketing.social-accounts';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'marketing/social-accounts';

    public static function getNavigationLabel(): string
    {
        return __('Social accounts');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Marketing');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Connect Greplio’s own LinkedIn, Facebook, Instagram and X accounts through bundle.social.');
    }

    /**
     * @return array<int, MarketingSocialAccount>
     */
    public function accounts(): array
    {
        return MarketingSocialAccount::query()->orderBy('platform')->get()->all();
    }

    public function bundleConfigured(): bool
    {
        return app(MarketingBundleSocialService::class)->isConfigured();
    }

    public function connect(MarketingPlatform $platform): void
    {
        $service = app(MarketingBundleSocialService::class);

        $result = $service->connectUrl(
            [$platform->bundlePlatform()],
            route('filament.admin.pages.marketing.social-accounts'),
        );

        if (! $result['ok'] || $result['url'] === null) {
            Notification::make()
                ->title(__('Could not start the connect flow'))
                ->body((string) $result['error'])
                ->danger()
                ->send();

            return;
        }

        $this->redirect($result['url']);
    }

    public function refresh(): void
    {
        $result = app(MarketingBundleSocialService::class)->syncAccounts();

        Notification::make()
            ->title($result['ok'] ? __('Accounts refreshed') : __('Refresh failed'))
            ->body($result['ok'] ? (string) $result['synced'].' '.__('accounts synced') : (string) $result['error'])
            ->{$result['ok'] ? 'success' : 'danger'}()
            ->send();
    }

    public function togglePublishing(int $accountId): void
    {
        $account = MarketingSocialAccount::query()->find($accountId);

        if ($account === null) {
            return;
        }

        $account->forceFill(['publishing_enabled' => ! $account->publishing_enabled])->save();
    }

    public function disconnect(int $accountId): void
    {
        $account = MarketingSocialAccount::query()->find($accountId);

        if ($account === null) {
            return;
        }

        // Greplio does not hold the provider token, so the account must be
        // disconnected from the bundle.social portal. Locally it is marked
        // disconnected immediately so it can never be a publish target.
        $account->forceFill([
            'status' => 'disconnected',
            'publishing_enabled' => false,
            'last_error' => __('Disconnected from the Greplio marketing panel.'),
        ])->save();

        Cache::forget('marketing:accounts');

        Notification::make()
            ->title(__('Account marked disconnected'))
            ->body(__('Remove the account from the bundle.social portal to revoke access.'))
            ->warning()
            ->send();
    }

    /**
     * @return array<int, MarketingPlatform>
     */
    public function connectablePlatforms(): array
    {
        return MarketingPlatform::v1Defaults();
    }
}
