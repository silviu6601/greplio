<?php

namespace App\Services\Prospects;

use Illuminate\Http\Request;

class ProspectAccessService
{
    public function __construct(private readonly ProspectSettingsService $settings) {}

    public function allows(Request $request): bool
    {
        if ($this->settings->accessMode() === 'public') {
            return true;
        }

        return (bool) $request->session()->get('prospect_dev_access', false);
    }

    public function grant(Request $request, string $code): bool
    {
        $configured = $this->settings->accessCode();

        if ($configured === '' || ! hash_equals($configured, trim($code))) {
            return false;
        }

        $request->session()->regenerate();
        $request->session()->put('prospect_dev_access', true);

        return true;
    }
}
