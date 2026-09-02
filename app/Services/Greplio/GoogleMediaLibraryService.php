<?php

namespace App\Services\Greplio;

use App\Constants\GreplioVisual;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Step 20C — bounded business/location media library.
 *
 * Reuses the existing Spatie Media Library (no new media table):
 *   - BrandVoiceSetting -> business_images / business_logo (shared)
 *   - Location          -> location_images
 * Provenance, category, approval and alt text live in media custom
 * properties; storage files use generated safe names on the canonical public
 * disk. Eligibility for automatic post reuse requires approved_for_posts=1.
 */
class GoogleMediaLibraryService
{
    public const COLLECTION_BUSINESS_IMAGES = GreplioVisual::COLLECTION_BUSINESS_IMAGES;

    public const COLLECTION_BUSINESS_LOGO = GreplioVisual::COLLECTION_BUSINESS_LOGO;

    public const COLLECTION_LOCATION_IMAGES = GreplioVisual::COLLECTION_LOCATION_IMAGES;

    public function businessOwner(Tenant $tenant): BrandVoiceSetting
    {
        return BrandVoiceSetting::query()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            ['tone' => 'professional'],
        );
    }

    public function addUpload(BrandVoiceSetting|Location $owner, string $collection, UploadedFile $file, string $category, ?string $alt = null): Media
    {
        $mime = strtolower((string) $file->getMimeType());
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new \InvalidArgumentException('unsupported_image_type');
        }
        $size = @getimagesize((string) $file->getRealPath());
        if (! is_array($size)) {
            throw new \InvalidArgumentException('malformed_image');
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        $safeExtension = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) ? $extension : 'png';

        return $owner
            ->addMedia($file)
            ->usingFileName(Str::uuid()->toString().'.'.$safeExtension)
            ->withCustomProperties([
                'category' => $category,
                'provenance' => GreplioVisual::PROVENANCE_CUSTOMER_UPLOAD,
                'approved_for_posts' => '1',
                'uploaded_by' => (string) (auth()->id() ?? 'system'),
                'alt' => (string) ($alt ?: ''),
            ])
            ->toMediaCollection($collection);
    }

    /**
     * Mark media uploaded through standard Filament upload fields with the
     * canonical approved/provenance metadata. Uploading into Brand Voice &
     * Visuals or a Location page is an explicit customer action, so approval
     * defaults to true but is stored as editable custom property.
     */
    public function annotateExisting(Media $media, string $category, ?string $alt = null): Media
    {
        $media->setCustomProperty('category', $category);
        $media->setCustomProperty('provenance', GreplioVisual::PROVENANCE_CUSTOMER_UPLOAD);
        $media->setCustomProperty('approved_for_posts', '1');
        $media->setCustomProperty('uploaded_by', (string) (auth()->id() ?? 'system'));
        if ($alt !== null && $alt !== '') {
            $media->setCustomProperty('alt', $alt);
        } else {
            $media->setCustomProperty('alt', Str::limit((string) ($media->getCustomProperty('alt') ?: $media->name), 160));
        }
        $media->save();

        return $media;
    }

    /**
     * Approved images eligible for posts, scoped to current business and
     * (optionally) current location. Bounded by $limit; never loads all
     * tenants' media.
     *
     * @return Collection<int, Media>
     */
    public function approvedFor(Tenant $tenant, ?Location $location = null, int $limit = 50): Collection
    {
        $owner = $this->businessOwner($tenant);

        $query = Media::query()
            ->whereIn('collection_name', [self::COLLECTION_BUSINESS_IMAGES, self::COLLECTION_BUSINESS_LOGO, self::COLLECTION_LOCATION_IMAGES])
            ->where(function ($query) use ($owner, $location, $tenant): void {
                $query->where(function ($query) use ($owner): void {
                    $query->where('model_type', BrandVoiceSetting::class)
                        ->where('model_id', $owner->id);
                });

                if ($location !== null && (int) $location->tenant_id === (int) $tenant->id) {
                    $query->orWhere(function ($query) use ($location): void {
                        $query->where('model_type', Location::class)
                            ->where('model_id', $location->id);
                    });
                }
            })
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(custom_properties, '$.approved_for_posts')) = '1'")
            ->latest('id')
            ->limit(max(1, $limit));

        return $query->get();
    }

    /**
     * @return array<string, string> label => media URL
     */
    public function postPickerOptions(Tenant $tenant, ?Location $location): array
    {
        $options = [];
        foreach ($this->approvedFor($tenant, $location) as $media) {
            $scope = $media->model_type === Location::class ? 'Location image' : 'Business image';
            $options[(string) $media->id] = $scope.' — '.Str::limit((string) ($media->getCustomProperty('alt') ?: $media->name), 60);
        }

        return $options;
    }

    public function sourceLabel(Media $media): string
    {
        $provenance = (string) $media->getCustomProperty('provenance');

        return match ($provenance) {
            GreplioVisual::PROVENANCE_CUSTOMER_UPLOAD => $media->model_type === Location::class ? 'Location image' : 'Business image',
            GreplioVisual::PROVENANCE_AI_GENERATED => 'AI generated',
            GreplioVisual::PROVENANCE_LEGACY_GENERATED => 'AI generated',
            default => 'Your image',
        };
    }

    public function canAccess(Tenant $tenant, Media $media, ?Location $location = null): bool
    {
        if ($media->model_type === BrandVoiceSetting::class) {
            $owner = BrandVoiceSetting::query()->whereKey($media->model_id)->first();

            return $owner !== null && (int) $owner->tenant_id === (int) $tenant->id;
        }

        if ($media->model_type === Location::class) {
            $owner = Location::query()->whereKey($media->model_id)->first();

            return $owner !== null
                && (int) $owner->tenant_id === (int) $tenant->id
                && ($location === null || (int) $owner->id === (int) $location->id);
        }

        return false;
    }

    public function deleteIfUnreferenced(Media $media): bool
    {
        $referenced = LocationSeoSuggestion::query()
            ->whereHas('media', fn ($query) => $query->whereKey($media->id))
            ->exists();

        if ($referenced) {
            return false;
        }

        $media->delete();

        return true;
    }

    /**
     * Deterministic relevance: higher score wins; returns 0 when the media is
     * not relevant to the post idea.
     */
    public function relevanceScore(Media $media, string $postText): int
    {
        $haystack = mb_strtolower(implode(' ', array_filter([
            (string) $media->getCustomProperty('alt'),
            (string) $media->getCustomProperty('category'),
            (string) $media->name,
        ])));
        $text = mb_strtolower($postText);
        $keywords = preg_split('/[^a-z0-9]+/u', $text) ?: [];
        $stop = ['the', 'and', 'for', 'our', 'your', 'with', 'from', 'that', 'this', 'are', 'you', 'have', 'not', 'new', 'more'];
        $score = 0;

        foreach ($keywords as $keyword) {
            $keyword = trim($keyword);
            if (mb_strlen($keyword) < 4 || in_array($keyword, $stop, true)) {
                continue;
            }
            if (str_contains($haystack, $keyword)) {
                $score += 2;
            }
        }

        $category = (string) $media->getCustomProperty('category');
        if (str_contains($text, 'smile') && in_array($category, ['lifestyle', 'service'], true)) {
            $score += 3;
        }
        if (str_contains($text, 'team') && $category === 'team') {
            $score += 4;
        }
        if (str_contains($text, 'review') && $category === 'promotion') {
            $score += 1;
        }

        return $score;
    }

    /**
     * @return array<string, string>
     */
    public static function categoryLabels(): array
    {
        return [
            GreplioVisual::MEDIA_GENERAL => 'General',
            GreplioVisual::MEDIA_LOGO => 'Logo',
            GreplioVisual::MEDIA_TEAM => 'Team',
            GreplioVisual::MEDIA_PREMISES => 'Premises',
            GreplioVisual::MEDIA_SERVICE => 'Service',
            GreplioVisual::MEDIA_PRODUCT => 'Product',
            GreplioVisual::MEDIA_LIFESTYLE => 'Lifestyle',
            GreplioVisual::MEDIA_PROMOTION => 'Promotion',
            GreplioVisual::MEDIA_EVENT => 'Event',
            GreplioVisual::MEDIA_OTHER => 'Other',
        ];
    }

    public function originalPath(Media $media): string
    {
        return Storage::disk($media->disk)->path($media->getPath());
    }
}
