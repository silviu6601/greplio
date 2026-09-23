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
        Schema::table('business_profile_snapshots', function (Blueprint $table): void {
            /* Step 36B — normalized customer-useful facts from my_business_info. */
            $table->json('seo_facts')->nullable()->after('raw_payload');
        });

        Schema::create('local_seo_competitor_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('location_id');
            /* Recurrence evidence comes from Local Visibility measurements. */
            $table->string('competitor_key');
            $table->string('name');
            $table->string('cid')->nullable();
            $table->string('place_id')->nullable();
            $table->unsignedInteger('recurrence')->default(0);
            $table->unsignedInteger('search_support')->default(0);
            $table->unsignedInteger('best_observed_position')->nullable();
            $table->string('source')->default('local_visibility');
            $table->string('identity_trust')->default('insufficient');
            $table->string('provider_slug')->nullable();
            $table->string('provider_status')->default('pending');
            $table->string('failure_reason')->nullable();
            $table->decimal('provider_cost_usd', 10, 6)->nullable();
            $table->json('facts')->nullable();
            $table->string('primary_category')->nullable();
            $table->json('additional_categories')->nullable();
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('booking_url')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_claimed')->nullable();
            $table->boolean('logo_present')->nullable();
            $table->boolean('main_image_present')->nullable();
            $table->unsignedInteger('total_photos')->nullable();
            $table->decimal('rating', 3, 2)->nullable();
            $table->unsignedInteger('review_count')->nullable();
            $table->json('rating_distribution')->nullable();
            $table->json('services')->nullable();
            $table->json('attributes')->nullable();
            $table->json('work_hours')->nullable();
            $table->json('place_topics')->nullable();
            $table->timestamp('observed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'competitor_key'], 'local_seo_competitor_unique');
            $table->index(['tenant_id', 'location_id', 'expires_at'], 'local_seo_competitor_freshness');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('local_seo_competitor_snapshots');

        Schema::table('business_profile_snapshots', function (Blueprint $table): void {
            $table->dropColumn('seo_facts');
        });
    }
};
