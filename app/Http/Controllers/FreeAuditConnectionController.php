<?php

namespace App\Http\Controllers;

use App\Models\FreeAuditConnection;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\Prospects\FreeAuditConnectionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class FreeAuditConnectionController extends Controller
{
    public function connect(Request $request, FreeAuditConnectionService $service): RedirectResponse
    {
        $key = 'free-audit-connect:'.hash('sha256', (string) $request->ip());

        if (! RateLimiter::attempt($key, 5, fn (): bool => true, 3600)) {
            session()->flash('free_audit_error', __('You can connect Google again in an hour. Please try the public audit instead.'));

            return redirect()->route('prospect-analysis.index');
        }

        try {
            $existing = $this->reusablePendingConnection();
            $started = $existing instanceof FreeAuditConnection
                ? $service->resume($existing)
                : $service->start();
        } catch (BundleSocialException $exception) {
            // A stale pending team may have been disconnected upstream.
            // Recover by starting a fresh connection instead of blocking the
            // visitor behind an expired bundle.social team.
            try {
                $started = $service->start();
            } catch (BundleSocialException $freshException) {
                session()->flash('free_audit_error', $freshException->getMessage());

                return redirect()->route('prospect-analysis.index');
            }
        }

        session()->put('free_audit_connection_uuid', $started['connection']->uuid);
        session()->put('free_audit_state_hash', hash('sha256', $started['state']));

        return redirect()->away($started['url']);
    }

    private function reusablePendingConnection(): ?FreeAuditConnection
    {
        $uuid = session('free_audit_connection_uuid');

        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        return FreeAuditConnection::query()
            ->where('uuid', $uuid)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function callback(Request $request, string $state, FreeAuditConnectionService $service): RedirectResponse
    {
        $error = $this->callbackError($request);

        if ($error !== '') {
            session()->flash('free_audit_error', $this->errorMessage($error));

            return redirect()->route('prospect-analysis.index');
        }

        try {
            $connection = $service->resolveByState(
                $state,
                (string) session('free_audit_state_hash', ''),
            );
            $channels = $service->channels($connection);
            $connection->forceFill([
                'status' => 'connected',
                'connected_at' => now(),
                'last_error' => null,
            ])->save();
        } catch (BundleSocialException $exception) {
            session()->flash('free_audit_error', $exception->getMessage());

            return redirect()->route('prospect-analysis.index');
        }

        session()->put('free_audit_connection_uuid', $connection->uuid);
        session()->forget('free_audit_state_hash');
        session()->put('free_audit_channels', $channels);

        return redirect()->route('free-audit.connected');
    }

    private function callbackError(Request $request): string
    {
        $error = $request->string('error')->toString();

        if ($error !== '') {
            return $error;
        }

        if ($request->has('google-business-not-enough-permissions')) {
            return 'google-business-not-enough-permissions';
        }

        return '';
    }

    private function errorMessage(string $error): string
    {
        $normalisedError = strtolower($error);

        if (str_contains($normalisedError, 'permission') || str_contains($normalisedError, 'not-enough-permissions')) {
            return __('Google needs permission to manage this business profile. Please connect again and allow access.');
        }

        if (str_contains($normalisedError, 'cancel') || str_contains($normalisedError, 'access_denied')) {
            return __('Google authorization was canceled. No changes were made, and you can try again when you are ready.');
        }

        if (str_contains($normalisedError, 'expired')) {
            return __('The Google authorization window expired. Please connect Google again.');
        }

        return __("I couldn't connect to Google. Please try again in a moment.");
    }
}
