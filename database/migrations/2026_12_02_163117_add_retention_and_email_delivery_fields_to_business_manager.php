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
        Schema::table('business_facts', function (Blueprint $table) {
            $table->timestamp('retention_expires_at')->nullable()->after('fresh_until');
            $table->index(['source_type', 'retention_expires_at']);
        });

        Schema::table('business_request_recipients', function (Blueprint $table) {
            $table->string('email_status')->default('pending')->after('delivery_status');
            $table->timestamp('email_sent_at')->nullable()->after('email_status');
            $table->text('email_failure')->nullable()->after('email_sent_at');
            $table->unsignedTinyInteger('reminder_count')->default(0)->after('email_failure');
            $table->timestamp('last_reminded_at')->nullable()->after('reminder_count');
        });

        Schema::table('business_ai_states', function (Blueprint $table) {
            $table->string('profile_audit_status')->default('idle')->after('assessment_status');
            $table->timestamp('last_profile_audit_at')->nullable()->after('last_successful_assessment_at');
            $table->timestamp('next_profile_audit_at')->nullable()->after('next_assessment_at');
            $table->index(['status', 'next_profile_audit_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('business_ai_states', function (Blueprint $table) {
            $table->dropIndex(['status', 'next_profile_audit_at']);
            $table->dropColumn(['profile_audit_status', 'last_profile_audit_at', 'next_profile_audit_at']);
        });

        Schema::table('business_request_recipients', function (Blueprint $table) {
            $table->dropColumn(['email_status', 'email_sent_at', 'email_failure', 'reminder_count', 'last_reminded_at']);
        });

        Schema::table('business_facts', function (Blueprint $table) {
            $table->dropIndex(['source_type', 'retention_expires_at']);
            $table->dropColumn('retention_expires_at');
        });
    }
};
