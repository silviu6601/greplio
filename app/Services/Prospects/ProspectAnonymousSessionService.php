<?php

namespace App\Services\Prospects;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProspectAnonymousSessionService
{
    public function id(Request $request): string
    {
        if (! $request->hasSession()) {
            $ephemeral = $request->attributes->get('prospect_ephemeral_session');

            if (! is_string($ephemeral)) {
                $ephemeral = 'ephemeral:'.Str::random(64);
                $request->attributes->set('prospect_ephemeral_session', $ephemeral);
            }

            return $ephemeral;
        }

        $existing = $request->session()->get('prospect.anonymous_id');

        if (is_string($existing) && strlen($existing) >= 40) {
            return $existing;
        }

        $id = Str::random(64);
        $request->session()->put('prospect.anonymous_id', $id);

        return $id;
    }

    public function hash(string $id): string
    {
        return hash('sha256', $id);
    }
}
