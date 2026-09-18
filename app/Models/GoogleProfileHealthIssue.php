<?php

namespace App\Models;

use App\Constants\GoogleProfileHealthDismissalReason;
use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Services\Greplio\ProfileManager\GoogleProfileIssuePredicate;
use Database\Factories\GoogleProfileHealthIssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 28B.1 — one persistent, actionable Profile Health issue.
 *
 * The stable identity is tenant + location + issue_key. A refreshed plan
 * updates this row; resolved and dismissed rows stay as history. The workflow
 * status is human-owned, while "is it still present" is always decided by the
 * deterministic verified profile facts.
 */
class GoogleProfileHealthIssue extends Model
{
    /** @use HasFactory<GoogleProfileHealthIssueFactory> */
    use HasFactory;

    public const ROLE_FIX_FIRST = 'fix_first';

    public const ROLE_NEXT = 'next';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'issue_key',
        'issue_role',
        'priority',
        'title',
        'why_it_matters',
        'how_to_fix_summary',
        'how_to_fix_steps',
        'how_to_fix_source',
        'action_capability',
        'action_type',
        'status',
        'resolution_source',
        'condition_signature',
        'first_detected_at',
        'last_detected_at',
        'last_verified_at',
        'resolved_at',
        'resolved_by',
        'verified_fixed_at',
        'dismissed_at',
        'dismissed_by',
        'dismissal_reason',
        'dismissal_note',
        'fact_basis',
        'plan_provenance',
        'verification',
    ];

    protected function casts(): array
    {
        return [
            'how_to_fix_steps' => 'array',
            'fact_basis' => 'array',
            'plan_provenance' => 'array',
            'verification' => 'array',
            'first_detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'resolved_at' => 'datetime',
            'verified_fixed_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function isOpen(): bool
    {
        return $this->status === GoogleProfileHealthIssueStatus::NEEDS_ACTION;
    }

    public function isResolved(): bool
    {
        return $this->status === GoogleProfileHealthIssueStatus::RESOLVED;
    }

    public function isDismissed(): bool
    {
        return $this->status === GoogleProfileHealthIssueStatus::DISMISSED;
    }

    public function isVerifiedFixed(): bool
    {
        return $this->isResolved()
            && $this->resolution_source === GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED;
    }

    public function statusLabel(): string
    {
        return GoogleProfileHealthIssueStatus::label((string) $this->status);
    }

    /**
     * The extra line that distinguishes a user claim from verified profile
     * truth, kept to one sentence.
     */
    public function statusDetail(): ?string
    {
        if ($this->isVerifiedFixed()) {
            return __('Verified fixed on Google');
        }

        if ($this->isResolved()) {
            return __('Waiting for next profile check');
        }

        if ($this->isDismissed()) {
            return GoogleProfileHealthDismissalReason::label($this->dismissal_reason);
        }

        return $this->verificationResult() === GoogleProfileIssuePredicate::RESULT_PRESENT
            ? __('Still detected on Google')
            : null;
    }

    public function verificationResult(): ?string
    {
        $verification = (array) ($this->verification ?? []);
        $result = $verification['result'] ?? null;

        return is_string($result) ? $result : null;
    }

    /**
     * The one-sentence verification state shown in the drawer.
     */
    public function verificationLabel(): string
    {
        if ($this->isVerifiedFixed()) {
            return __('Verified fixed on Google');
        }

        if ($this->isResolved()) {
            return __('Waiting for next profile check');
        }

        if ($this->isDismissed()) {
            return __('You dismissed this recommendation.');
        }

        return match ($this->verificationResult()) {
            GoogleProfileIssuePredicate::RESULT_PRESENT => __('Still detected on Google'),
            GoogleProfileIssuePredicate::RESULT_FIXED => __('Verified fixed on Google'),
            default => __('Greplio has not been able to check this against the current profile yet.'),
        };
    }

    /**
     * What Greplio actually looked at, for the drawer's provenance line.
     */
    public function verificationSourceLabel(): ?string
    {
        $verification = (array) ($this->verification ?? []);
        $source = $verification['source'] ?? null;

        if (! is_string($source) || $source === '') {
            return null;
        }

        return $source;
    }

    public function capabilityLabel(): string
    {
        return match ($this->action_capability) {
            GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO => __('Greplio can do this'),
            GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO => __('Needs your details'),
            default => __('You change this in Google'),
        };
    }

    public function actionLabel(): string
    {
        if ($this->action_capability === GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO) {
            return __('Needs your details');
        }

        if ($this->action_capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO
            && str_contains((string) $this->issue_key, 'post')) {
            return __('Create Google Post');
        }

        return __('Open Google');
    }
}
