<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('review_request_sending_settings', function (Blueprint $table) {
            $table->string('smtp_host')->nullable()->after('sms_enabled');
            $table->unsignedInteger('smtp_port')->nullable()->after('smtp_host');
            $table->string('smtp_encryption', 20)->nullable()->after('smtp_port');
            $table->string('smtp_username')->nullable()->after('smtp_encryption');
            $table->text('smtp_password_encrypted')->nullable()->after('smtp_username');
            $table->string('imap_host')->nullable()->after('reply_to_email');
            $table->unsignedInteger('imap_port')->nullable()->after('imap_host');
            $table->string('imap_encryption', 20)->nullable()->after('imap_port');
            $table->string('imap_username')->nullable()->after('imap_encryption');
            $table->text('imap_password_encrypted')->nullable()->after('imap_username');
            $table->string('twilio_from_number')->nullable()->after('use_tenant_twilio_credentials');
        });

        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->boolean('is_selected')->default(true)->after('channel');
            $table->timestamp('excluded_at')->nullable()->after('is_selected');
            $table->string('excluded_reason')->nullable()->after('excluded_at');
        });

        Schema::table('review_request_campaigns', function (Blueprint $table) {
            $table->string('scheduled_timezone')->nullable()->after('scheduled_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_campaigns', function (Blueprint $table) {
            $table->dropColumn('scheduled_timezone');
        });

        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['is_selected', 'excluded_at', 'excluded_reason']);
        });

        Schema::table('review_request_sending_settings', function (Blueprint $table) {
            $table->dropColumn([
                'smtp_host',
                'smtp_port',
                'smtp_encryption',
                'smtp_username',
                'smtp_password_encrypted',
                'imap_host',
                'imap_port',
                'imap_encryption',
                'imap_username',
                'imap_password_encrypted',
                'twilio_from_number',
            ]);
        });
    }
};
