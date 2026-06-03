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
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('external_location_identity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_slug')->index();
            $table->string('external_review_id');
            $table->string('review_url')->nullable();
            $table->string('reviewer_name')->nullable();
            $table->string('reviewer_profile_url')->nullable();
            $table->string('reviewer_profile_image_url')->nullable();
            $table->unsignedTinyInteger('rating')->index();
            $table->unsignedTinyInteger('rating_max')->default(5);
            $table->text('review_text')->nullable();
            $table->text('original_review_text')->nullable();
            $table->string('original_language')->nullable();
            $table->timestamp('reviewed_at')->nullable()->index();
            $table->text('owner_reply_text')->nullable();
            $table->timestamp('owner_replied_at')->nullable();
            $table->boolean('is_answered')->default(false)->index();
            $table->string('sentiment')->nullable();
            $table->boolean('is_risky')->default(false)->index();
            $table->unsignedTinyInteger('risk_score')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('external_location_identity_id');
            $table->index('external_review_id');
            $table->index('sentiment');
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'provider_slug']);
            $table->unique(['tenant_id', 'location_id', 'provider_slug', 'external_review_id'], 'reviews_tenant_location_provider_external_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
