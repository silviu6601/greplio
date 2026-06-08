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
        Schema::create('review_request_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_request_template_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('review_request_asset_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('channel', 20);
            $table->string('status', 20)->default('draft');
            $table->string('subject')->nullable();
            $table->text('message_body');
            $table->string('review_url', 2048);
            $table->string('review_url_source', 40)->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('eligible_recipients_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'channel', 'status'], 'rr_campaigns_tenant_location_channel_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_request_campaigns');
    }
};
