<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 4A — Local Visibility & Competitor Evidence Foundation.
     *
     * Smallest durable evidence layer for measured Google Maps local
     * searches:
     *
     * - location_visibility_terms: grounded tracked search terms (provenance
     *   required: source_type/source_id/metadata explain WHY we track them).
     * - location_visibility_snapshots: point-in-time provider evidence
     *   (append-only; a new snapshot never overwrites an old one).
     * - location_visibility_results: normalized local search results in the
     *   snapshot (position, business identifiers, provider-reported
     *   rating/review-count where available).
     *
     * No API keys, authorization headers, or full provider responses are
     * stored; only safe identifiers (task id, check_url) and normalized
     * evidence.
     */
    public function up(): void
    {
        Schema::create('location_visibility_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('term', 191)->index();
            $table->string('source_type', 80)->index();
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'term'], 'lvt_tenant_location_term_unique');
        });

        Schema::create('location_visibility_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tracked_term_id')->nullable()->constrained('location_visibility_terms')->nullOnDelete();
            $table->timestamp('searched_at');
            $table->decimal('search_origin_latitude', 10, 7)->nullable();
            $table->decimal('search_origin_longitude', 10, 7)->nullable();
            $table->string('search_origin_label')->nullable();
            $table->string('provider', 40)->default('dataforseo');
            $table->boolean('target_found')->default(false);
            $table->unsignedInteger('target_position')->nullable();
            $table->unsignedInteger('result_count')->default(0);
            $table->string('provider_task_id')->nullable();
            $table->string('check_url', 500)->nullable();
            $table->decimal('provider_cost', 12, 6)->nullable();
            $table->string('status', 40)->default('success')->index();
            $table->string('error_class', 80)->nullable();
            $table->string('error_summary', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'tracked_term_id', 'searched_at'], 'lvs_tenant_loc_term_searched_idx');
        });

        Schema::create('location_visibility_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('location_visibility_snapshots')->cascadeOnDelete();
            $table->unsignedInteger('position')->index();
            $table->string('business_name', 255);
            $table->string('place_id', 191)->nullable()->index();
            $table->string('feature_id', 191)->nullable()->index();
            $table->string('address', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('rating_value', 3, 1)->nullable();
            $table->unsignedSmallInteger('rating_max')->nullable();
            $table->unsignedInteger('votes_count')->nullable();
            $table->boolean('is_target')->default(false)->index();
            $table->string('result_type', 40)->default('local_search_result')->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['snapshot_id', 'position'], 'lvr_snapshot_position_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_visibility_results');
        Schema::dropIfExists('location_visibility_snapshots');
        Schema::dropIfExists('location_visibility_terms');
    }
};
