<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

#[Signature('greplio:doctor-https')]
#[Description('Diagnose Greplio HTTPS/proxy/Vite settings without printing secrets.')]
class GreplioDoctorHttpsCommand extends Command
{
    public function handle(): int
    {
        $appUrl = (string) config('app.url');
        $assetUrl = (string) config('app.asset_url');
        $forceHttps = filter_var(config('app.force_https'), FILTER_VALIDATE_BOOL);
        $sessionSecure = filter_var(config('session.secure'), FILTER_VALIDATE_BOOL);
        $trustedProxies = (string) config('app.trusted_proxies', '');
        $hotExists = File::exists(public_path('hot'));
        $manifestExists = File::exists(public_path('build/manifest.json'));
        $forceSchemeActive = $forceHttps || Str::startsWith($appUrl, 'https://');

        if ($forceSchemeActive) {
            URL::forceScheme('https');
        }

        $livewireUpdateUrl = url('/livewire/update');
        $assetProbeUrl = asset('build/manifest.json');

        $checks = [
            'APP_URL is https' => Str::startsWith($appUrl, 'https://'),
            'ASSET_URL is https' => Str::startsWith($assetUrl, 'https://'),
            'FORCE_HTTPS is true' => $forceHttps,
            'SESSION_SECURE_COOKIE is true' => $sessionSecure,
            'public/hot is absent' => ! $hotExists,
            'public/build/manifest.json exists' => $manifestExists,
            'generated Livewire URL is https' => Str::startsWith($livewireUpdateUrl, 'https://'),
            'generated asset URL is browser-safe' => $this->assetUrlIsSafe($assetProbeUrl),
        ];

        $this->table(['Field', 'Value'], [
            ['app.url', $appUrl],
            ['app.asset_url', $assetUrl],
            ['app.force_https', $this->boolValue($forceHttps)],
            ['session.secure', $this->boolValue($sessionSecure)],
            ['trusted proxies', $trustedProxies === '' ? '(not configured)' : $trustedProxies],
            ['request scheme assumption', $forceSchemeActive ? 'https forced for generated URLs' : 'request/proxy dependent'],
            ['URL::forceScheme active', $this->boolValue($forceSchemeActive)],
            ['public/hot exists', $hotExists ? 'yes' : 'no'],
            ['public/build/manifest.json exists', $manifestExists ? 'yes' : 'no'],
            ['generated livewire update URL', $livewireUpdateUrl],
            ['generated asset probe URL', $assetProbeUrl],
        ]);

        foreach ($checks as $label => $passed) {
            $this->line(($passed ? '[OK] ' : '[FAIL] ').$label);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    private function assetUrlIsSafe(string $assetUrl): bool
    {
        if (str_contains($assetUrl, '127.0.0.1:5173') || str_contains($assetUrl, 'localhost:5173')) {
            return false;
        }

        return Str::startsWith($assetUrl, ['https://', '/build', 'build/']);
    }

    private function boolValue(mixed $value): string
    {
        return filter_var($value, FILTER_VALIDATE_BOOL) ? 'true' : 'false';
    }
}
