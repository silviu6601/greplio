<?php

namespace App\Http\Controllers\Auth\Trait;

use App\Models\User;
use Illuminate\Support\Facades\Redirect;

trait RedirectAwareTrait
{
    protected function getRedirectUrl(?User $user): string
    {
        // Change this if you want to redirect to a different page after login

        if (! $user) {
            return route('home');
        }

        // Someone who signs in while continuing from a report goes back to it.
        if (! $user->is_admin && filled(session('prospect_conversion.report_uuid'))) {
            return route('prospect-connect.show');
        }

        if (Redirect::getIntendedUrl() !== null && rtrim(Redirect::getIntendedUrl(), '/') !== rtrim((route('home')), '/')) {
            return Redirect::getIntendedUrl();
        }

        if ($user->is_admin) {
            return route('filament.admin.pages.dashboard');
        }

        return route('dashboard');
    }
}
