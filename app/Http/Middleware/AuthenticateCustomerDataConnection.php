<?php

namespace App\Http\Middleware;

use App\Constants\CustomerDataConnectionStatus;
use App\Models\CustomerDataConnection;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token auth for the customer-data ingestion API.
 *
 * The token is stored hashed (sha256) and is revocable. The resolved
 * connection + tenant are attached to the request for downstream use. Token
 * lookups never log the raw token.
 */
class AuthenticateCustomerDataConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        $authorization = $request->bearerToken();

        if (! is_string($authorization) || $authorization === '') {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $connection = CustomerDataConnection::query()
            ->where('token_hash', CustomerDataConnection::hashToken($authorization))
            ->first();

        if ($connection === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        if ($connection->status !== CustomerDataConnectionStatus::ACTIVE) {
            return response()->json(['error' => 'credential_revoked'], 403);
        }

        $request->attributes->set('customer_data_connection', $connection);
        $request->attributes->set('customer_data_tenant', $connection->tenant);

        return $next($request);
    }
}
