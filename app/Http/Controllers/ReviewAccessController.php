<?php

namespace App\Http\Controllers;

use App\Support\ReviewAccess;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewAccessController extends Controller
{
    private const TYPES = [
        'html' => 'text/html; charset=UTF-8', 'json' => 'application/json', 'txt' => 'text/plain; charset=UTF-8', 'md' => 'text/plain; charset=UTF-8',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'zip' => 'application/zip', 'css' => 'text/css', 'js' => 'text/javascript', 'pdf' => 'application/pdf',
    ];

    public function __invoke(string $set, int $expires, string $signature, string $path): BinaryFileResponse
    {
        abort_unless($expires >= now()->getTimestamp() && hash_equals(ReviewAccess::signature($set, $expires), $signature), 403);

        $root = realpath(Storage::disk('local')->path("private/review/{$set}"));
        $file = $root === false ? false : realpath("{$root}/{$path}");
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        abort_unless($file !== false && $type !== null && str_starts_with($file, $root.DIRECTORY_SEPARATOR) && is_file($file), 404);

        return response()->file($file, ['Content-Type' => $type, 'Cache-Control' => 'private, no-store, max-age=0', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }
}
