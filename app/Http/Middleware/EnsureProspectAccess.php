<?php

namespace App\Http\Middleware;

use App\Services\Prospects\ProspectAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProspectAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app(ProspectAccessService::class)->allows($request)) {
            return $next($request);
        }

        return redirect()->route('prospect-access.show', ['intended' => $request->fullUrl()]);
    }
}
