<?php

namespace App\Models;

use Database\Factories\ReviewProviderMappingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewProviderMapping extends Model
{
    /** @use HasFactory<ReviewProviderMappingFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'greplio_review_id',
        'bundle_review_import_run_id',
        'provider_workspace_id',
        'provider',
        'provider_team_id',
        'provider_social_account_id',
        'provider_review_id',
        'external_review_id',
        'external_destination_id',
        'verification_method',
        'verified_at',
        'status',
        'metadata',
    ];

    protected $attributes = [
        'provider' => 'bundlesocial',
        'verification_method' => 'EXACT',
        'status' => 'eligible',
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class, 'greplio_review_id');
    }

    public function importRun(): BelongsTo
    {
        return $this->belongsTo(BundleReviewImportRun::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SocialWorkspace::class, 'provider_workspace_id');
    }

    public function isExactlyWritable(): bool
    {
        return $this->status === 'eligible'
            && $this->verification_method === 'EXACT'
            && $this->verified_at !== null
            && filled($this->provider_review_id)
            && filled($this->external_review_id)
            && filled($this->external_destination_id);
    }
}
