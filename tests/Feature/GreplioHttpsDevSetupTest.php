<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class GreplioHttpsDevSetupTest extends TestCase
{
    private string $hotPath;

    private string $manifestPath;

    private bool $hotExisted;

    private ?string $hotContents;

    private bool $manifestExisted;

    private ?string $manifestContents;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotPath = public_path('hot');
        $this->manifestPath = public_path('build/manifest.json');
        $this->hotExisted = File::exists($this->hotPath);
        $this->hotContents = $this->hotExisted ? File::get($this->hotPath) : null;
        $this->manifestExisted = File::exists($this->manifestPath);
        $this->manifestContents = $this->manifestExisted ? File::get($this->manifestPath) : null;

        URL::forceScheme(null);
    }

    protected function tearDown(): void
    {
        URL::forceScheme(null);

        $this->restoreFile($this->hotPath, $this->hotExisted, $this->hotContents);
        $this->restoreFile($this->manifestPath, $this->manifestExisted, $this->manifestContents);

        parent::tearDown();
    }

    public function test_app_service_provider_forces_https_when_app_url_is_https(): void
    {
        URL::forceScheme(null);
        config()->set('app.url', 'https://dev.greplio.com');
        config()->set('app.force_https', false);

        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', url('/livewire/update'));
    }

    public function test_force_https_true_forces_https_generated_urls(): void
    {
        URL::forceScheme(null);
        config()->set('app.url', 'http://dev.greplio.com');
        config()->set('app.force_https', true);

        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', url('/livewire/update'));
    }

    public function test_doctor_command_fails_when_public_hot_exists(): void
    {
        $this->configureHealthyHttps();
        $this->ensureManifestExists();
        File::put($this->hotPath, 'http://127.0.0.1:5173');

        $this->artisan('greplio:doctor-https')->assertFailed();
    }

    public function test_doctor_command_fails_when_app_url_is_http(): void
    {
        $this->configureHealthyHttps([
            'app.url' => 'http://dev.greplio.com',
        ]);
        $this->ensureHotMissing();
        $this->ensureManifestExists();

        $this->artisan('greplio:doctor-https')->assertFailed();
    }

    public function test_doctor_command_passes_when_https_assets_and_manifest_are_ready(): void
    {
        $this->configureHealthyHttps();
        $this->ensureHotMissing();
        $this->ensureManifestExists();

        $this->artisan('greplio:doctor-https')->assertSuccessful();
    }

    public function test_fix_dev_assets_command_deletes_public_hot(): void
    {
        File::put($this->hotPath, 'http://127.0.0.1:5173');

        $this->artisan('greplio:fix-dev-assets')->assertSuccessful();

        $this->assertFalse(File::exists($this->hotPath));
    }

    public function test_fix_dev_assets_command_does_not_print_secrets(): void
    {
        File::put($this->hotPath, 'http://127.0.0.1:5173');
        config()->set('services.dataforseo.password', 'super-secret-dataforseo-password');
        config()->set('app.key', 'base64:super-secret-app-key');

        $exitCode = Artisan::call('greplio:fix-dev-assets');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('super-secret-dataforseo-password', $output);
        $this->assertStringNotContainsString('super-secret-app-key', $output);
    }

    public function test_generated_livewire_update_url_uses_https(): void
    {
        config()->set('app.url', 'https://dev.greplio.com');
        config()->set('app.force_https', true);

        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', url('/livewire/update'));
    }

    public function test_https_commands_do_not_reference_dataforseo_services(): void
    {
        $this->assertStringNotContainsString('DataForSeo', File::get(app_path('Console/Commands/GreplioDoctorHttpsCommand.php')));
        $this->assertStringNotContainsString('DataForSeo', File::get(app_path('Console/Commands/GreplioFixDevAssetsCommand.php')));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configureHealthyHttps(array $overrides = []): void
    {
        foreach (array_merge([
            'app.url' => 'https://dev.greplio.com',
            'app.asset_url' => 'https://dev.greplio.com',
            'app.force_https' => true,
            'app.trusted_proxies' => '*',
            'session.secure' => true,
        ], $overrides) as $key => $value) {
            config()->set($key, $value);
        }
    }

    private function ensureHotMissing(): void
    {
        if (File::exists($this->hotPath)) {
            File::delete($this->hotPath);
        }
    }

    private function ensureManifestExists(): void
    {
        File::ensureDirectoryExists(dirname($this->manifestPath));
        File::put($this->manifestPath, $this->manifestContents ?: '{}');
    }

    private function restoreFile(string $path, bool $existed, ?string $contents): void
    {
        if ($existed) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, (string) $contents);

            return;
        }

        if (File::exists($path)) {
            File::delete($path);
        }
    }
}
