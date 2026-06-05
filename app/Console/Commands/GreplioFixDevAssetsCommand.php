<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('greplio:fix-dev-assets {--keep-hot}')]
#[Description('Remove browser-facing local Vite hot file and print safe dev asset diagnostics.')]
class GreplioFixDevAssetsCommand extends Command
{
    public function handle(): int
    {
        $hotPath = public_path('hot');
        $manifestPath = public_path('build/manifest.json');

        if (! $this->option('keep-hot') && File::exists($hotPath)) {
            File::delete($hotPath);
            $this->info('Deleted public/hot.');
        } elseif ($this->option('keep-hot')) {
            $this->warn('Kept public/hot because --keep-hot was provided.');
        } else {
            $this->info('public/hot was already absent.');
        }

        $this->table(['Field', 'Value'], [
            ['APP_URL', (string) config('app.url')],
            ['ASSET_URL', (string) config('app.asset_url')],
            ['FORCE_HTTPS', $this->boolValue(config('app.force_https'))],
            ['SESSION_SECURE_COOKIE', $this->boolValue(config('session.secure'))],
            ['public/hot exists', File::exists($hotPath) ? 'yes' : 'no'],
            ['public/build/manifest.json exists', File::exists($manifestPath) ? 'yes' : 'no'],
        ]);

        if (! File::exists($manifestPath)) {
            $this->warn('Vite build manifest is missing.');
        }

        $this->line('Next commands for public dev.greplio.com:');
        $this->line('npm run build');
        $this->line('php artisan optimize:clear');
        $this->line('php artisan view:clear');

        return self::SUCCESS;
    }

    private function boolValue(mixed $value): string
    {
        return filter_var($value, FILTER_VALIDATE_BOOL) ? 'true' : 'false';
    }
}
