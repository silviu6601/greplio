<?php

namespace App\Models;

use Database\Factories\ReviewRequestSendingSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewRequestSendingSetting extends Model
{
    /** @use HasFactory<ReviewRequestSendingSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'email_enabled',
        'sms_enabled',
        'from_name',
        'from_email',
        'reply_to_email',
        'sms_from_number',
        'use_tenant_twilio_credentials',
        'twilio_account_sid_encrypted',
        'twilio_auth_token_encrypted',
        'twilio_messaging_service_sid_encrypted',
        'default_email_footer',
        'default_sms_footer',
        'compliance_acknowledged_at',
        'compliance_acknowledged_by_user_id',
        'metadata',
    ];

    protected $attributes = [
        'email_enabled' => false,
        'sms_enabled' => false,
        'use_tenant_twilio_credentials' => false,
    ];

    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'sms_enabled' => 'boolean',
            'use_tenant_twilio_credentials' => 'boolean',
            'twilio_account_sid_encrypted' => 'encrypted',
            'twilio_auth_token_encrypted' => 'encrypted',
            'twilio_messaging_service_sid_encrypted' => 'encrypted',
            'compliance_acknowledged_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function complianceAcknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'compliance_acknowledged_by_user_id');
    }
}
