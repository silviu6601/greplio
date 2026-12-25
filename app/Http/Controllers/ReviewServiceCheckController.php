<?php

namespace App\Http\Controllers;

use App\Services\ProfileOptimization\Score\Assessment\ServiceEntryCheck;
use App\Support\ReviewAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/** Checks a service an owner types into a report, for holders of that report's access link. */
class ReviewServiceCheckController extends Controller
{
    private const DAILY_LIMIT = 500;

    public function __invoke(Request $request, ServiceEntryCheck $check, string $set, int $expires, string $signature): JsonResponse
    {
        abort_unless($expires >= now()->getTimestamp() && hash_equals(ReviewAccess::signature($set, $expires), $signature), 403);

        $data = $request->validate(['report' => ['required', 'string', 'alpha_dash', 'max:40'], 'entry' => ['required', 'string', 'max:200']]);
        // The business context is kept server side, so a caller cannot supply their own.
        $path = "private/profile-score/context-{$set}.json";
        $business = json_decode((string) (Storage::disk('local')->exists($path) ? Storage::disk('local')->get($path) : ''), true)[$data['report']] ?? null;
        abort_unless(is_array($business), 404);
        abort_unless(RateLimiter::attempt("service-check:{$set}", self::DAILY_LIMIT, fn (): bool => true, 86400), 429);

        return response()->json(['type' => $check->classify($data['entry'], $business)])->header('Cache-Control', 'private, no-store');
    }
}
