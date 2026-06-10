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
        'slack_enabled',
        'slack_webhook_url_encrypted',
        'teams_enabled',
        'teams_webhook_url_encrypted',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password_encrypted',
        'from_name',
        'from_email',
        'reply_to_email',
        'imap_host',
        'imap_port',
        'imap_encryption',
        'imap_username',
        'imap_password_encrypted',
        'sms_from_number',
        'use_tenant_twilio_credentials',
        'twilio_from_number',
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
        'slack_enabled' => false,
        'teams_enabled' => false,
        'use_tenant_twilio_credentials' => false,
    ];

    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'sms_enabled' => 'boolean',
            'slack_enabled' => 'boolean',
            'teams_enabled' => 'boolean',
            'use_tenant_twilio_credentials' => 'boolean',
            'slack_webhook_url_encrypted' => 'encrypted',
            'teams_webhook_url_encrypted' => 'encrypted',
            'smtp_password_encrypted' => 'encrypted',
            'imap_password_encrypted' => 'encrypted',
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
