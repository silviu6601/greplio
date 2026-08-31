<?php

namespace App\Dto;

/**
 * Canonical Next Best Action candidate (Step 5A).
 *
 * A bounded, derived-in-memory contract produced from EXISTING specialized
 * manager outputs. The candidate never re-diagnoses the domain; it only
 * carries the manager's actionable result + arbitration metadata. Priority
 * class is a named, documented band (never an opaque composite score).
 */
class GreplioNextBestActionCandidate
{
    public function __construct(
        public readonly string $sourceManager,
        public readonly string $actionOwner,
        public readonly string $actionType,
        public readonly string $reasonCode,
        public readonly string $title,
        public readonly string $summary,
        public readonly string $priorityClass,
        public readonly string $businessImpactType,
        public readonly int $urgency,
        public readonly bool $needsHuman,
        public readonly bool $greplioAlreadyHandling,
        public readonly bool $preparedWorkExists,
        public readonly bool $blocksExistingValue,
        public readonly ?int $targetLocationId,
        public readonly ?string $targetLocationName,
        public readonly string $targetResourceType,
        public readonly ?int $targetResourceId,
        public readonly string $deepLink,
        public readonly string $freshness,
        public readonly ?string $observedAt,
        public readonly string $stableKey,
        public readonly ?string $sourceEvidenceFingerprint,
        public readonly string $whyNow,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source_manager' => $this->sourceManager,
            'action_owner' => $this->actionOwner,
            'action_type' => $this->actionType,
            'reason_code' => $this->reasonCode,
            'title' => $this->title,
            'summary' => $this->summary,
            'priority_class' => $this->priorityClass,
            'business_impact_type' => $this->businessImpactType,
            'urgency' => $this->urgency,
            'needs_human' => $this->needsHuman,
            'greplio_already_handling' => $this->greplioAlreadyHandling,
            'prepared_work_exists' => $this->preparedWorkExists,
            'blocks_existing_value' => $this->blocksExistingValue,
            'target_location_id' => $this->targetLocationId,
            'target_location_name' => $this->targetLocationName,
            'target_resource_type' => $this->targetResourceType,
            'target_resource_id' => $this->targetResourceId,
            'deep_link' => $this->deepLink,
            'freshness' => $this->freshness,
            'observed_at' => $this->observedAt,
            'stable_key' => $this->stableKey,
            'source_evidence_fingerprint' => $this->sourceEvidenceFingerprint,
            'why_now' => $this->whyNow,
        ];
    }
}
