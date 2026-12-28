<?php

namespace App\Http\Middleware;

use App\Services\LocationContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RememberSelectedLocation
{
    public function __construct(private readonly LocationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $location = $request->route('location');
        $tenant = Filament::getTenant();

        if (is_numeric($location) && $tenant !== null && $request->user() !== null) {
            $this->context->remember($request->user(), $tenant, (int) $location);
        }

        return $next($request);
    }
}
