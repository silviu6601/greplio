<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_twin_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('identity');
            $table->json('public_profile')->nullable();
            $table->json('review_summary')->nullable();
            $table->json('changes')->nullable();
            $table->char('content_hash', 64)->nullable();
            // Newest provider observation applied, so an older result never replaces it.
            $table->timestamp('profile_observed_at')->nullable();
            $table->timestamps();
            $table->unique(['location_id', 'version']);
        });

        Schema::create('business_twin_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('source', 30);
            $table->string('operation', 30);
            $table->string('trigger', 20);
            $table->string('status', 20)->index();
            $table->string('google_location_id')->nullable();
            $table->string('provider_task_id', 64)->nullable();
            $table->string('provider_status_code', 10)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->unsignedSmallInteger('requested_count')->nullable();
            $table->unsignedSmallInteger('returned_count')->nullable();
            $table->unsignedSmallInteger('persisted_count')->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->unsignedInteger('version')->nullable();
            $table->boolean('changed')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->index(['location_id', 'operation']);
        });

        // Public review evidence. Replies are still managed from business_reviews only.
        Schema::create('business_public_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('review_id', 191);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('review_text')->nullable();
            $table->text('original_review_text')->nullable();
            $table->string('original_language', 12)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('observed_at');
            $table->text('owner_reply')->nullable();
            $table->text('original_owner_reply')->nullable();
            $table->timestamp('owner_replied_at')->nullable();
            $table->json('highlights')->nullable();
            $table->timestamps();
            $table->unique(['location_id', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_public_reviews');
        Schema::dropIfExists('business_twin_runs');
        Schema::dropIfExists('business_twin_versions');
    }
};
