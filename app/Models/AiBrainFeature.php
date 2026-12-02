<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiBrainFeature extends Model
{
    protected $fillable = [
        'key',
        'name',
        'description',
        'status',
        'implementation_status',
        'research_status',
        'research_objectives',
        'approved_sources',
        'research_schedule',
        'research_enabled',
        'last_successful_research_at',
        'next_research_at',
        'research_cost_limit',
        'research_cost_total',
        'evaluation_status',
        'limitations',
        'safety_requirements',
        'owner',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'research_objectives' => 'array',
            'approved_sources' => 'array',
            'research_enabled' => 'boolean',
            'last_successful_research_at' => 'datetime',
            'next_research_at' => 'datetime',
            'research_cost_limit' => 'decimal:6',
            'research_cost_total' => 'decimal:6',
        ];
    }

    public function prompts(): HasMany
    {
        return $this->hasMany(AiBrainPrompt::class);
    }

    public function researchRuns(): HasMany
    {
        return $this->hasMany(AiResearchRun::class);
    }

    public function knowledgeVersions(): HasMany
    {
        return $this->hasMany(AiKnowledgeVersion::class);
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(AiImprovementProposal::class);
    }

    public function costReservations(): HasMany
    {
        return $this->hasMany(AiCostReservation::class);
    }

    public function activeKnowledgeVersion(): ?AiKnowledgeVersion
    {
        return $this->knowledgeVersions()->where('status', 'active')->latest('version')->first();
    }

    public function isResearchDue(): bool
    {
        return $this->research_enabled
            && $this->research_status !== 'paused'
            && ($this->next_research_at === null || $this->next_research_at->isPast());
    }

    public function isKnowledgeStale(): bool
    {
        return $this->last_successful_research_at === null
            || $this->next_research_at === null
            || $this->next_research_at->isPast();
    }
}
