<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\ContentManager\PhotoRequestService;
use App\Services\LocationAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PhotoUploadController extends Controller
{
    public function show(string $uuid, PhotoRequestService $service)
    {
        $request = $service->findByUuid($uuid);

        try {
            $service->assertUploadable($request);
        } catch (\Throwable $exception) {
            return view('photo-requests.unavailable', ['message' => $exception->getMessage()]);
        }

        return view('photo-requests.upload', ['photoRequest' => $request]);
    }

    public function store(string $uuid, Request $request, PhotoRequestService $service)
    {
        $photoRequest = $service->findByUuid($uuid);

        try {
            $service->assertUploadable($photoRequest);
        } catch (\Throwable $exception) {
            return back()->withErrors(['photo' => $exception->getMessage()]);
        }

        $validated = $request->validate([
            'photo' => ['required', 'file', 'max:8192'],
            'consent' => ['required', 'accepted'],
            'source_note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->upload($photoRequest, $validated['photo'], true, (string) ($validated['source_note'] ?? ''));
        } catch (\Throwable $exception) {
            return back()->withErrors(['photo' => $exception->getMessage()]);
        }

        return view('photo-requests.received');
    }

    public function preview(int $id, PhotoRequestService $service): StreamedResponse
    {
        $user = auth()->user();
        $location = Location::query()
            ->where('tenant_id', $user?->current_tenant_id)
            ->whereHas('photoRequests', fn ($query): mixed => $query->whereKey($id))
            ->firstOrFail();
        abort_unless(app(LocationAccessService::class)->canManage($user, $location), 403);

        $path = $service->previewPath($location, $id);
        $disk = Storage::disk('local');
        abort_if(! $disk->exists($path), 404);

        return response()->stream(
            fn () => fpassthru($disk->readStream($path)),
            200,
            ['Content-Type' => $disk->mimeType($path), 'Content-Disposition' => 'inline'],
        );
    }
}
