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
        Schema::create('business_profile_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('external_location_identity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_slug')->index();
            $table->string('business_name')->nullable();
            $table->decimal('rating', 3, 2)->nullable();
            $table->unsignedInteger('review_count')->nullable();
            $table->json('rating_distribution')->nullable();
            $table->string('primary_category')->nullable();
            $table->json('additional_categories')->nullable();
            $table->text('address')->nullable();
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('domain')->nullable();
            $table->json('work_hours')->nullable();
            $table->text('description')->nullable();
            $table->string('main_image_url')->nullable();
            $table->unsignedInteger('total_photos')->nullable();
            $table->boolean('is_claimed')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('external_location_identity_id');
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'provider_slug']);
            $table->index('synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_profile_snapshots');
    }
};
