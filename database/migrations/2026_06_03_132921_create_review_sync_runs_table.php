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
        Schema::create('review_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('external_location_identity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_slug')->index();
            $table->string('status')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('requested_depth')->default(0);
            $table->unsignedInteger('reviews_found')->default(0);
            $table->unsignedInteger('new_reviews_count')->default(0);
            $table->unsignedInteger('updated_reviews_count')->default(0);
            $table->text('error_message')->nullable();
            $table->string('raw_task_id')->nullable();
            $table->string('cursor')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('external_location_identity_id');
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'provider_slug']);
            $table->index(['tenant_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_sync_runs');
    }
};
