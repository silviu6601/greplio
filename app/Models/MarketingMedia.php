<?php

namespace App\Models;

use App\Constants\MarketingMediaStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MarketingMedia extends Model
{
    use HasUuids;

    protected $fillable = [
        'marketing_post_id',
        'uuid',
        'type',
        'disk',
        'storage_path',
        'mime',
        'width',
        'height',
        'alt_text',
        'generation_prompt',
        'provider',
        'model',
        'bundle_upload_id',
        'bundle_remote_reference',
        'status',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public static function booted(): void
    {
        static::creating(function (MarketingMedia $media): void {
            if (blank($media->uuid)) {
                $media->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return BelongsTo<MarketingPost, $this>
     */
    public function marketingPost(): BelongsTo
    {
        return $this->belongsTo(MarketingPost::class);
    }

    public function statusEnum(): MarketingMediaStatus
    {
        return MarketingMediaStatus::tryFrom((string) $this->status) ?? MarketingMediaStatus::PENDING;
    }

    public function absolutePath(): string
    {
        return Storage::disk($this->disk ?: 'public')->path($this->storage_path);
    }

    public function url(): ?string
    {
        return Storage::disk($this->disk ?: 'public')->url($this->storage_path);
    }
}
