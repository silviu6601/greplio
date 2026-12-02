<?php

namespace App\Models;

use Database\Factories\BusinessAiStateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessAiState extends Model
{
    /** @use HasFactory<BusinessAiStateFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'status',
        'assessment_status',
        'profile_audit_status',
        'profile_guard_status',
        'profile_guard_risk_level',
        'assessment_frequency',
        'objectives',
        'operational_constraints',
        'confirmed_contact',
        'last_assessment_started_at',
        'last_successful_assessment_at',
        'last_profile_audit_at',
        'last_profile_guard_at',
        'next_assessment_at',
        'next_profile_audit_at',
        'next_profile_guard_at',
        'last_job_dispatched_at',
        'assessment_count',
        'last_error_category',
        'last_error_message',
    ];

    protected function casts(): array
    {
        return [
            'objectives' => 'array',
            'operational_constraints' => 'array',
            'confirmed_contact' => 'array',
            'last_assessment_started_at' => 'datetime',
            'last_successful_assessment_at' => 'datetime',
            'last_profile_audit_at' => 'datetime',
            'last_profile_guard_at' => 'datetime',
            'next_assessment_at' => 'datetime',
            'next_profile_audit_at' => 'datetime',
            'next_profile_guard_at' => 'datetime',
            'last_job_dispatched_at' => 'datetime',
            'assessment_count' => 'integer',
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

    public function assessments(): HasMany
    {
        return $this->location->hasMany(BusinessAssessment::class, 'location_id');
    }

    public function isPaused(): bool
    {
        return $this->status !== 'active';
    }

    public function isDue(): bool
    {
        return $this->status === 'active'
            && ! in_array($this->assessment_status, ['queued', 'running'], true)
            && ($this->next_assessment_at === null || $this->next_assessment_at->isPast());
    }
}
