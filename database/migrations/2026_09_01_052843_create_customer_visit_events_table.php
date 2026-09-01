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
        Schema::create('customer_visit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained('customer_data_connections')->nullOnDelete();
            $table->string('source_type');
            $table->string('source_connection_id')->nullable();
            $table->string('external_event_id')->nullable();
            $table->string('idempotency_key');
            $table->string('event_type');
            $table->string('customer_external_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->string('language')->nullable();
            $table->string('email_permission_state')->default('not_provided');
            $table->string('sms_permission_state')->default('not_provided');
            $table->string('permission_source')->nullable();
            $table->timestamp('permission_captured_at')->nullable();
            $table->string('status')->default('accepted')->index();
            $table->string('error_reason')->nullable();
            $table->boolean('test_data')->default(false);
            $table->foreignId('recipient_id')->nullable()->constrained('review_request_recipients')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('ingested_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'location_id', 'status']);
            $table->index(['tenant_id', 'connection_id', 'created_at']);
            $table->index(['tenant_id', 'occurred_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_visit_events');
    }
};
