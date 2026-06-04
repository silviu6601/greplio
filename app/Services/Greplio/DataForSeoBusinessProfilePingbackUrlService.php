<?php

namespace App\Services\Greplio;

use Illuminate\Support\Str;

class DataForSeoBusinessProfilePingbackUrlService
{
    public function pingbackUrl(): ?string
    {
        $baseUrl = $this->baseUrl();

        if ($baseUrl === null) {
            return null;
        }

        return $baseUrl.'/api/greplio/dataforseo/business-profiles/pingback?token='.$this->token().'&id=$id';
    }

    public function token(): string
    {
        return hash_hmac('sha256', 'dataforseo-business-profiles-pingback', (string) config('app.key'));
    }

    public function tokenIsValid(?string $token): bool
    {
        return is_string($token) && hash_equals($this->token(), $token);
    }

    private function baseUrl(): ?string
    {
        $baseUrl = trim((string) config('services.dataforseo.pingback_base_url'));

        if ($baseUrl === '') {
            return null;
        }

        $host = parse_url($baseUrl, PHP_URL_HOST);
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);

        if (! in_array($scheme, ['https', 'http'], true) || ! is_string($host)) {
            return null;
        }

        if (Str::of($host)->lower()->is(['localhost', '127.0.0.1', '::1']) || Str::of($host)->lower()->endsWith('.local')) {
            return null;
        }

        return Str::of($baseUrl)->rtrim('/')->toString();
    }
}
