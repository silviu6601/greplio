<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class ProspectClaimController extends Controller
{
    public function show(): View|RedirectResponse
    {
        if (! auth()->check()) {
            return redirect()->route('register');
        }

        $conversion = session('prospect_conversion');

        if (! is_array($conversion) || blank($conversion['report_uuid'] ?? null)) {
            return redirect()->route('prospect-analysis.index');
        }

        return view('prospects.connect', [
            'businessName' => (string) ($conversion['business_name'] ?? ''),
            'address' => (string) ($conversion['address'] ?? ''),
            'reportUuid' => (string) $conversion['report_uuid'],
        ]);
    }
}
