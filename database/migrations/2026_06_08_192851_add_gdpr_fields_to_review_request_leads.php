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
        Schema::table('review_request_recipients', function (Blueprint $table) {
            $table->string('consent_source')->nullable()->after('source');
            $table->timestamp('consented_at')->nullable()->after('consent_source');
            $table->string('consent_ip', 45)->nullable()->after('consented_at');
            $table->text('consent_note')->nullable()->after('consent_ip');
            $table->timestamp('email_opted_out_at')->nullable()->after('opted_out_at');
            $table->timestamp('sms_opted_out_at')->nullable()->after('email_opted_out_at');
            $table->string('unsubscribe_token', 96)->nullable()->unique()->after('opt_out_reason');
            $table->timestamp('gdpr_deleted_at')->nullable()->after('unsubscribe_token');
        });

        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->json('consent_snapshot')->nullable()->after('excluded_reason');
            $table->timestamp('unsubscribed_at')->nullable()->after('consent_snapshot');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['consent_snapshot', 'unsubscribed_at']);
        });

        Schema::table('review_request_recipients', function (Blueprint $table) {
            $table->dropUnique(['unsubscribe_token']);
            $table->dropColumn([
                'consent_source',
                'consented_at',
                'consent_ip',
                'consent_note',
                'email_opted_out_at',
                'sms_opted_out_at',
                'unsubscribe_token',
                'gdpr_deleted_at',
            ]);
        });
    }
};
