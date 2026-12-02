<?php

namespace App\Http\Controllers;

use App\Services\Prospects\ProspectAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProspectAccessController extends Controller
{
    public function show(Request $request): View
    {
        return view('prospects.access', [
            'intended' => $this->safeIntended($request),
        ]);
    }

    public function store(Request $request, ProspectAccessService $access): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:200']]);

        if (! $access->grant($request, $validated['code'])) {
            throw ValidationException::withMessages(['code' => __('That DEV access code is not valid.')]);
        }

        return redirect()->to($this->safeIntended($request));
    }

    private function safeIntended(Request $request): string
    {
        $intended = (string) $request->query('intended', route('prospect-analysis.index'));
        $parts = parse_url($intended);
        $host = $parts['host'] ?? null;

        if (! is_array($parts)
            || ($host !== null && $host !== $request->getHost())
            || ! in_array($parts['scheme'] ?? 'http', ['http', 'https'], true)) {
            return route('prospect-analysis.index');
        }

        return $intended;
    }
}
