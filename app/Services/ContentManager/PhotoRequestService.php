<?php

namespace App\Services\ContentManager;

use App\Models\BusinessContentItem;
use App\Models\Location;
use App\Models\PhotoRequest;
use App\Models\User;
use App\Services\LocationAccessService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Secure, scoped, expiring photo collection for one business location.
 *
 * Upload links are single-purpose unguessable URLs bound to the exact
 * location. Files are stored on the private disk and are never exposed
 * publicly; the owner sees them through an authorized preview route only.
 */
class PhotoRequestService
{
    private const ALLOWED_MIME = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    private const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly LocationAccessService $access) {}

    public function createRequest(Location $location, User $user, string $requestText, ?int $contentId = null, int $expiresInHours = 72): PhotoRequest
    {
        $this->authorizeOwner($location, $user);

        if (trim($requestText) === '') {
            throw new InvalidArgumentException('Describe the photo that would help.');
        }

        $contentItem = null;

        if ($contentId !== null) {
            $contentItem = $location->businessContentItems()->findOrFail($contentId);
            $contentItem->forceFill([
                'media_request' => ['request' => trim($requestText), 'requested_at' => now()->toIso8601String()],
                'status' => 'needs_media',
            ])->save();
        }

        return PhotoRequest::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_content_item_id' => $contentItem?->getKey(),
            'requested_by' => $user->getKey(),
            'request_text' => trim($requestText),
            'status' => 'pending',
            'expires_at' => now()->addHours($expiresInHours),
            'single_use' => true,
        ]);
    }

    public function upload(
        PhotoRequest $request,
        UploadedFile $file,
        bool $consent,
        string $sourceNote = '',
    ): PhotoRequest {
        if (! $consent) {
            throw new InvalidArgumentException('Consent is required before a photograph can be uploaded.');
        }

        if ($request->expires_at !== null && $request->expires_at->isPast()) {
            throw new LogicException('This upload link has expired.');
        }

        $this->validateFile($file);
        $claimed = PhotoRequest::query()
            ->whereKey($request->getKey())
            ->where('status', 'pending')
            ->update(['status' => 'uploading']);

        if ($claimed === 0) {
            $request->refresh();

            if ($request->status === 'uploaded' && $request->single_use) {
                throw new LogicException('This upload link has already been used.');
            }

            throw new LogicException('This upload link is no longer available.');
        }

        $name = Str::uuid().'.'.$file->getClientOriginalExtension();
        $directory = 'photo-uploads/'.$request->tenant_id.'/'.$request->location_id.'/'.$request->uuid;

        try {
            $path = Storage::disk('local')->putFileAs($directory, $file, $name);

            if ($path === false) {
                throw new \RuntimeException('The photograph could not be stored safely.');
            }

            $request->forceFill([
                'status' => 'uploaded',
                'storage_path' => $path,
                'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'consent_confirmed_at' => now(),
                'source_note' => mb_substr(trim($sourceNote), 0, 500),
            ])->save();

            return $request->refresh();
        } catch (\Throwable $exception) {
            PhotoRequest::query()
                ->whereKey($request->getKey())
                ->where('status', 'uploading')
                ->update(['status' => 'pending']);

            throw $exception;
        }
    }

    public function approve(Location $location, User $user, int $photoRequestId): PhotoRequest
    {
        $this->authorizeOwner($location, $user);
        $request = $this->forLocation($location, $photoRequestId);

        if ($request->status !== 'uploaded') {
            throw new LogicException('A photograph can only be approved after it has been uploaded.');
        }

        $request->forceFill([
            'status' => 'approved',
            'approved_by' => $user->getKey(),
            'approved_at' => now(),
        ])->save();

        if ($request->business_content_item_id !== null) {
            BusinessContentItem::query()->whereKey($request->business_content_item_id)->update([
                'media_request' => [
                    'request' => $request->request_text,
                    'requested_at' => $request->created_at?->toIso8601String(),
                    'photo_request_id' => $request->getKey(),
                    'approved_at' => now()->toIso8601String(),
                ],
            ]);
        }

        return $request->refresh();
    }

    public function reject(Location $location, User $user, int $photoRequestId, string $reason = ''): PhotoRequest
    {
        $this->authorizeOwner($location, $user);
        $request = $this->forLocation($location, $photoRequestId);
        $request->forceFill([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejected_reason' => mb_substr(trim($reason), 0, 500),
        ])->save();

        return $request->refresh();
    }

    public function findByUuid(string $uuid): PhotoRequest
    {
        return PhotoRequest::query()->where('uuid', $uuid)->firstOrFail();
    }

    public function assertUploadable(PhotoRequest $request): void
    {
        if ($request->expires_at !== null && $request->expires_at->isPast()) {
            throw new LogicException('This upload link has expired.');
        }

        if ($request->status === 'uploaded' && $request->single_use) {
            throw new LogicException('This upload link has already been used.');
        }

        if (! in_array($request->status, ['pending', 'uploaded'], true)) {
            throw new LogicException('This upload link is no longer available.');
        }
    }

    public function previewPath(Location $location, int $photoRequestId): string
    {
        $request = $this->forLocation($location, $photoRequestId);

        if (! in_array($request->status, ['uploaded', 'approved'], true) || $request->storage_path === null) {
            throw new LogicException('This photograph is not available for preview.');
        }

        return $request->storage_path;
    }

    private function forLocation(Location $location, int $photoRequestId): PhotoRequest
    {
        return PhotoRequest::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->findOrFail($photoRequestId);
    }

    private function authorizeOwner(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            abort(403);
        }
    }

    private function validateFile(UploadedFile $file): void
    {
        if ($file->getSize() > self::MAX_BYTES) {
            throw new InvalidArgumentException('The photograph exceeds the 8 MB size limit.');
        }

        $mime = $file->getMimeType();

        if (! array_key_exists($mime, self::ALLOWED_MIME)) {
            throw new InvalidArgumentException('Only JPEG, PNG or WebP photographs are supported.');
        }

        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! is_array($info) || ($info[2] ?? null) !== self::ALLOWED_MIME[$mime]) {
            throw new InvalidArgumentException('The uploaded file is not a valid photograph.');
        }
    }
}
