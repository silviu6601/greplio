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
        Schema::create('business_content_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_growth_plan_id')->nullable()->constrained('business_growth_plans')->nullOnDelete();
            $table->foreignId('growth_opportunity_id')->nullable()->constrained('growth_opportunities')->nullOnDelete();
            $table->string('source_opportunity_version', 64)->nullable();
            $table->string('source_evidence_fingerprint', 64)->nullable();
            $table->string('content_type', 40);
            $table->string('status', 40)->default('draft');
            $table->unsignedInteger('proposal_version')->default(1);
            $table->string('content_hash', 64)->nullable();
            $table->string('approved_content_hash', 64)->nullable();
            $table->string('title')->nullable();
            $table->text('summary')->nullable();
            $table->string('purpose')->nullable();
            $table->string('customer_intent')->nullable();
            $table->string('related_service')->nullable();
            $table->json('keyword_cluster')->nullable();
            $table->json('evidence')->nullable();
            $table->json('draft')->nullable();
            $table->text('body')->nullable();
            $table->string('call_to_action')->nullable();
            $table->string('cta_url')->nullable();
            $table->json('media_request')->nullable();
            $table->string('destination')->default('google_business_profile');
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('provider_request_id')->nullable();
            $table->string('external_resource_id')->nullable();
            $table->string('provider_status')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            $table->string('dedupe_key')->unique();
            $table->timestamp('retention_expires_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'status']);
            $table->index(['tenant_id', 'location_id', 'scheduled_for']);
            $table->index(['tenant_id', 'location_id', 'content_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_content_items');
    }
};
