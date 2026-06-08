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
        Schema::create('review_request_sending_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->boolean('email_enabled')->default(false);
            $table->boolean('sms_enabled')->default(false);
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->string('reply_to_email')->nullable();
            $table->string('sms_from_number')->nullable();
            $table->boolean('use_tenant_twilio_credentials')->default(false);
            $table->text('twilio_account_sid_encrypted')->nullable();
            $table->text('twilio_auth_token_encrypted')->nullable();
            $table->text('twilio_messaging_service_sid_encrypted')->nullable();
            $table->text('default_email_footer')->nullable();
            $table->text('default_sms_footer')->nullable();
            $table->timestamp('compliance_acknowledged_at')->nullable();
            $table->unsignedBigInteger('compliance_acknowledged_by_user_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('tenant_id');
            $table->foreign('compliance_acknowledged_by_user_id', 'rr_settings_ack_user_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_request_sending_settings');
    }
};
