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
        Schema::create('review_request_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('channel_preference', 20)->nullable();
            $table->boolean('email_consent')->default(false);
            $table->boolean('sms_consent')->default(false);
            $table->timestamp('opted_out_at')->nullable();
            $table->string('opt_out_reason')->nullable();
            $table->string('source', 20)->default('manual');
            $table->timestamp('last_sent_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'email'], 'rr_recipients_tenant_location_email_unique');
            $table->unique(['tenant_id', 'location_id', 'phone_normalized'], 'rr_recipients_tenant_location_phone_unique');
            $table->index(['tenant_id', 'location_id', 'source']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_request_recipients');
    }
};
