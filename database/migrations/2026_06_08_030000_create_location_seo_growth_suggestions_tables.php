<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_seo_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_profile_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source')->default('dataforseo');
            $table->unsignedInteger('posts_count')->default(0);
            $table->timestamp('latest_post_at')->nullable();
            $table->integer('days_since_latest_post')->nullable();
            $table->boolean('main_image_present')->nullable();
            $table->boolean('logo_present')->nullable();
            $table->unsignedInteger('total_photos')->nullable();
            $table->decimal('rating', 3, 2)->nullable();
            $table->unsignedInteger('review_count')->nullable();
            $table->json('categories')->nullable();
            $table->unsignedTinyInteger('profile_completeness_score')->nullable();
            $table->json('missing_profile_fields')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id'], 'locseo_snap_tenant_loc_idx');
            $table->index(['tenant_id', 'synced_at'], 'locseo_snap_tenant_synced_idx');
        });

        Schema::create('location_business_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('source')->default('dataforseo');
            $table->string('provider_post_hash');
            $table->text('post_text')->nullable();
            $table->timestamp('post_date')->nullable();
            $table->text('post_url')->nullable();
            $table->unsignedInteger('image_count')->default(0);
            $table->string('post_type')->nullable();
            $table->timestamp('source_synced_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'provider_post_hash'], 'loc_bus_posts_unique');
            $table->index(['tenant_id', 'location_id', 'post_date'], 'loc_bus_posts_date_idx');
        });

        Schema::create('location_seo_event_opportunities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('source_type');
            $table->string('title');
            $table->text('summary')->nullable();
            $table->date('event_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->json('category_match')->nullable();
            $table->text('source_url')->nullable();
            $table->string('source_domain')->nullable();
            $table->unsignedTinyInteger('relevance_score')->default(0);
            $table->unsignedTinyInteger('confidence_score')->default(0);
            $table->string('status')->default('discovered');
            $table->timestamp('discovered_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'status'], 'locseo_evt_status_idx');
            $table->index(['tenant_id', 'location_id', 'event_date'], 'locseo_evt_date_idx');
            $table->index(['tenant_id', 'location_id', 'source_type'], 'locseo_evt_source_idx');
        });

        Schema::create('location_growth_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->json('planned_services')->nullable();
            $table->json('planned_products')->nullable();
            $table->json('planned_offers')->nullable();
            $table->json('planned_events')->nullable();
            $table->text('notes')->nullable();
            $table->date('active_from')->nullable();
            $table->date('active_until')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id'], 'loc_growth_plan_unique');
        });

        Schema::create('location_seo_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_seo_snapshot_id')->nullable();
            $table->unsignedBigInteger('location_seo_event_opportunity_id')->nullable();
            $table->string('suggestion_type');
            $table->string('priority');
            $table->string('status')->default('suggested');
            $table->string('title');
            $table->text('summary');
            $table->text('suggested_post_text')->nullable();
            $table->text('suggested_photo_brief')->nullable();
            $table->json('suggested_article_outline')->nullable();
            $table->json('suggested_keywords')->nullable();
            $table->string('suggested_cta')->nullable();
            $table->string('suggested_timing')->nullable();
            $table->text('reason')->nullable();
            $table->json('evidence')->nullable();
            $table->string('source_event_title')->nullable();
            $table->date('source_event_date')->nullable();
            $table->string('source_domain')->nullable();
            $table->string('ai_provider')->nullable();
            $table->string('ai_model')->nullable();
            $table->string('prompt_version')->nullable();
            $table->string('input_hash')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('location_seo_snapshot_id', 'locseo_sugg_snap_fk')->references('id')->on('location_seo_snapshots')->nullOnDelete();
            $table->foreign('location_seo_event_opportunity_id', 'locseo_sugg_evt_fk')->references('id')->on('location_seo_event_opportunities')->nullOnDelete();
            $table->index(['tenant_id', 'location_id', 'status'], 'locseo_sugg_status_idx');
            $table->index(['tenant_id', 'suggestion_type'], 'locseo_sugg_type_idx');
            $table->index(['tenant_id', 'priority'], 'locseo_sugg_priority_idx');
            $table->index(['tenant_id', 'input_hash'], 'locseo_sugg_hash_idx');
        });

        Schema::create('location_seo_suggestion_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_seo_suggestion_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type');
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->string('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('location_seo_suggestion_id', 'locseo_sugg_evt_sugg_fk')->references('id')->on('location_seo_suggestions')->cascadeOnDelete();
            $table->index(['tenant_id', 'location_id'], 'locseo_sugg_evt_tenant_loc_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_seo_suggestion_events');
        Schema::dropIfExists('location_seo_suggestions');
        Schema::dropIfExists('location_growth_plans');
        Schema::dropIfExists('location_seo_event_opportunities');
        Schema::dropIfExists('location_business_posts');
        Schema::dropIfExists('location_seo_snapshots');
    }
};
