<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Step 27A.1 — one frozen, immutable structured Google review policy snapshot.
 *
 * Immutability is enforced on the model: a frozen pack can never be updated or
 * deleted through Eloquent, so a benchmark that pins a version keeps that
 * version for every review even if caches are cleared or the official sources
 * are refreshed again later (a new refresh freezes a new row).
 *
 * @property int $id
 * @property string $version
 * @property string $hash
 * @property string $category_version
 * @property \Illuminate\Support\Carbon|null $refreshed_at
 * @property \Illuminate\Support\Carbon|null $frozen_at
 * @property string $source_status
 * @property array<int, array<string, mixed>> $official_sources
 * @property array<int, array<string, mixed>> $categories
 * @property array<string, mixed> $payload
 */
class ReportabilityPolicyPack extends Model
{
    protected $fillable = [
        'version',
        'hash',
        'category_version',
        'refreshed_at',
        'frozen_at',
        'source_status',
        'official_sources',
        'categories',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'refreshed_at' => 'datetime',
            'frozen_at' => 'datetime',
            'official_sources' => 'array',
            'categories' => 'array',
            'payload' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('reportability_policy_pack_is_immutable');
        });

        static::deleting(function (): void {
            throw new RuntimeException('reportability_policy_pack_is_immutable');
        });
    }
}
