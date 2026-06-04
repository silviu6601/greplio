<?php

namespace App\Services\Greplio;

use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use Throwable;

class DataForSeoConnectionCheckService
{
    public function __construct(
        private DataForSeoClient $client,
    ) {}

    /**
     * @return array{ok: bool, title: string, message: string}
     */
    public function check(): array
    {
        if (blank(config('services.dataforseo.login')) || blank(config('services.dataforseo.password'))) {
            return [
                'ok' => false,
                'title' => __('DataForSEO credentials missing'),
                'message' => __('Add DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD before running live syncs.'),
            ];
        }

        try {
            $this->client->getUserData();

            return [
                'ok' => true,
                'title' => __('DataForSEO connection ready'),
                'message' => __('Greplio can authenticate with DataForSEO. You can queue a live sync for one location.'),
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'title' => __('DataForSEO connection failed'),
                'message' => $this->safeMessage($exception->getMessage()),
            ];
        }
    }

    private function safeMessage(string $message): string
    {
        foreach ($this->configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return blank($message)
            ? __('DataForSEO could not be reached. Check credentials and try again.')
            : $message;
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect([
            config('services.dataforseo.login'),
            config('services.dataforseo.password'),
        ])
            ->filter(fn (mixed $value): bool => is_string($value) && filled($value))
            ->values()
            ->all();
    }
}
