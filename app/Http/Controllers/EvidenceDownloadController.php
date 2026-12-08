<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EvidenceDownloadController extends Controller
{
    private const FILENAME_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._-]*\.(zip|sha256)$/';

    public function download(string $file): StreamedResponse
    {
        abort_unless((bool) preg_match(self::FILENAME_PATTERN, $file), 404);

        $path = 'private/evidence/'.$file;

        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $file, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
