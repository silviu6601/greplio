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
        Schema::create('review_request_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('review_request_campaigns')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('review_request_recipients')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('destination_email')->nullable();
            $table->string('destination_phone')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('skip_reason')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('personalized_subject')->nullable();
            $table->text('personalized_body')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'recipient_id'], 'rr_campaign_recipient_unique');
            $table->index(['tenant_id', 'location_id', 'status'], 'rr_campaign_recipients_tenant_location_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_request_campaign_recipients');
    }
};
