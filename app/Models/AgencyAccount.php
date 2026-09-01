<?php

namespace App\Models;

use Database\Factories\AgencyAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgencyAccount extends Model
{
    /** @use HasFactory<AgencyAccountFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'owner_user_id',
        'status',
        'logo_path',
        'report_header',
        'report_footer',
        'contact_email',
        'accent_color',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function clientRelationships(): HasMany
    {
        return $this->hasMany(AgencyTenant::class, 'agency_id');
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(AgencyUserAssignment::class, 'agency_id');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(ManagementTemplate::class, 'agency_id');
    }

    public function clientSummaries(): HasMany
    {
        return $this->hasMany(AgencyClientSummary::class, 'agency_id');
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(AgencyAuditEvent::class, 'agency_id');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
