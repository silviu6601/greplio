<?php

namespace App\Models;

use App\Constants\CustomerIssueStatus;
use Database\Factories\CustomerIssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 26B — one customer-facing Customer Issue per review.
 *
 * The row holds the workflow state (needs attention / watching / resolved /
 * dismissed) and the pointer to the canonical analysis the manager is working
 * from. Classification always comes from customer_issue_analyses.
 */
class CustomerIssue extends Model
{
    /** @use HasFactory<CustomerIssueFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'analysis_id',
        'status',
        'resolved_at',
        'dismissed_at',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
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

    /**
     * @return BelongsTo<Review, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    /**
     * @return BelongsTo<CustomerIssueAnalysis, $this>
     */
    public function analysis(): BelongsTo
    {
        return $this->belongsTo(CustomerIssueAnalysis::class, 'analysis_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, CustomerIssueStatus::open(), true);
    }
}
