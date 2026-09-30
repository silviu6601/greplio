<?php

namespace App\Filament\Admin\Pages\Marketing;

use App\Constants\MarketingApprovalMode;
use App\Constants\MarketingPlatform;
use App\Models\MarketingContentPillar;
use App\Models\MarketingForbiddenClaim;
use App\Models\MarketingProductFact;
use App\Models\MarketingSetting;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Admin → Marketing → Settings.
 *
 * Shows configuration state, never secrets: only "configured ✓" style
 * indicators for providers.
 */
class Settings extends Page
{
    protected string $view = 'filament.admin.pages.marketing.settings';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'marketing/settings';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Settings');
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
        return __('Brand voice, approved facts, claim safety and autonomous cadence for Greplio’s own marketing.');
    }

    public function mount(): void
    {
        $settings = MarketingSetting::current();

        $this->data = [
            'brand_name' => $settings->brand_name,
            'website_url' => $settings->website_url,
            'positioning' => $settings->positioning,
            'promise' => $settings->promise,
            'primary_cta' => $settings->primary_cta,
            'primary_cta_url' => $settings->primary_cta_url,
            'audience' => implode("\n", (array) ($settings->audience ?? [])),
            'tone' => implode(', ', (array) ($settings->tone ?? [])),
            'social_automation_enabled' => $settings->social_automation_enabled,
            'social_frequency_days' => $settings->social_frequency_days,
            'social_preferred_time' => $settings->social_preferred_time,
            'social_enabled_platforms' => $settings->enabledPlatforms(),
            'social_approval_mode' => $settings->social_approval_mode,
            'social_image_generation' => $settings->social_image_generation,
            'social_pillar_rotation' => $settings->social_pillar_rotation,
            'blog_social_promotion' => $settings->blog_social_promotion,
            'automation_paused' => $settings->automation_paused,
            'timezone' => $settings->resolvedTimezone(),
            'duplicate_window_days' => $settings->duplicate_window_days,
        ];
    }

    public function save(): void
    {
        $settings = MarketingSetting::current();

        $platforms = array_values(array_filter(
            (array) ($this->data['social_enabled_platforms'] ?? []),
            static fn ($value): bool => is_string($value) && MarketingPlatform::tryFrom($value) !== null,
        ));

        $settings->forceFill([
            'brand_name' => (string) ($this->data['brand_name'] ?? 'Greplio'),
            'website_url' => $this->nullable($this->data['website_url'] ?? null),
            'positioning' => $this->nullable($this->data['positioning'] ?? null),
            'promise' => $this->nullable($this->data['promise'] ?? null),
            'primary_cta' => $this->nullable($this->data['primary_cta'] ?? null),
            'primary_cta_url' => $this->nullable($this->data['primary_cta_url'] ?? null),
            'audience' => $this->lines($this->data['audience'] ?? ''),
            'tone' => $this->commaList($this->data['tone'] ?? ''),
            'social_automation_enabled' => (bool) ($this->data['social_automation_enabled'] ?? false),
            'social_frequency_days' => min(30, max(1, (int) ($this->data['social_frequency_days'] ?? 3))),
            'social_preferred_time' => (string) ($this->data['social_preferred_time'] ?? '10:00'),
            'social_enabled_platforms' => $platforms,
            'social_approval_mode' => in_array($this->data['social_approval_mode'] ?? '', array_column(MarketingApprovalMode::cases(), 'value'), true)
                ? $this->data['social_approval_mode']
                : MarketingApprovalMode::DRAFT_FOR_REVIEW->value,
            'social_image_generation' => (bool) ($this->data['social_image_generation'] ?? false),
            'social_pillar_rotation' => (bool) ($this->data['social_pillar_rotation'] ?? false),
            'blog_social_promotion' => (bool) ($this->data['blog_social_promotion'] ?? false),
            'automation_paused' => (bool) ($this->data['automation_paused'] ?? false),
            'timezone' => (string) ($this->data['timezone'] ?? config('app.timezone')),
            'duplicate_window_days' => min(365, max(1, (int) ($this->data['duplicate_window_days'] ?? 30))),
        ])->save();

        Notification::make()->title(__('Marketing settings saved'))->success()->send();
    }

    public function pause(): void
    {
        MarketingSetting::current()->forceFill(['automation_paused' => true])->save();
        $this->data['automation_paused'] = true;

        Notification::make()
            ->title(__('Marketing automation paused'))
            ->body(__('No new autonomous work will be generated. Already-scheduled remote posts stay scheduled.'))
            ->warning()
            ->send();
    }

    /**
     * @return array<int, MarketingContentPillar>
     */
    public function pillars(): array
    {
        return MarketingContentPillar::query()->orderBy('sort')->get()->all();
    }

    /**
     * @return array<int, MarketingProductFact>
     */
    public function facts(): array
    {
        return MarketingProductFact::query()->orderBy('id')->get()->all();
    }

    /**
     * @return array<int, MarketingForbiddenClaim>
     */
    public function claims(): array
    {
        return MarketingForbiddenClaim::query()->orderBy('id')->get()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function providerStatus(): array
    {
        $textProvider = (string) (config('services.greplio.marketing.text.provider')
            ?: config('services.greplio.ai_manager.provider'));
        $fallback = (string) config('services.greplio.marketing.text.fallback_provider');
        $imageProvider = (string) config('services.greplio.marketing.image.provider');
        $bundle = app(MarketingBundleSocialService::class);

        return [
            'text' => [$textProvider, $this->providerConfigured($textProvider)],
            'fallback' => [$fallback, $fallback !== '' && $this->providerConfigured($fallback)],
            'image' => [$imageProvider, $this->providerConfigured($imageProvider)],
            'bundle' => [
                $bundle->isConfigured() ? 'configured' : 'not configured',
                $bundle->isConfigured(),
            ],
            'webhook' => [
                filled(config('services.bundle_social.marketing_webhook_secret')) ? 'configured' : 'not configured',
                filled(config('services.bundle_social.marketing_webhook_secret')),
            ],
            'accounts' => [
                (string) MarketingSocialAccount::query()->publishing()->count(),
                MarketingSocialAccount::query()->publishing()->exists(),
            ],
            'external_write_gate' => [
                GreplioExternalWriteGate::class,
                (bool) config('services.greplio.external_writes.enabled', false),
            ],
        ];
    }

    public function timezones(): array
    {
        return [
            'UTC' => 'UTC',
            'Europe/Bucharest' => 'Europe/Bucharest',
            'Europe/London' => 'Europe/London',
            'Europe/Berlin' => 'Europe/Berlin',
            'America/New_York' => 'America/New_York',
            'America/Chicago' => 'America/Chicago',
            'America/Los_Angeles' => 'America/Los_Angeles',
            'Australia/Sydney' => 'Australia/Sydney',
        ];
    }

    private function providerConfigured(string $provider): bool
    {
        return $provider !== '' && filled(config("services.greplio.ai_manager.providers.{$provider}.api_key"));
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return array<int, string>
     */
    private function lines(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $value) ?: [])));
    }

    /**
     * @return array<int, string>
     */
    private function commaList(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
