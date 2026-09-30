<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Greplio corporate marketing domain (platform-owned, global).
 *
 * These records promote Greplio itself from the super-admin panel. They are
 * deliberately NOT tenant-scoped: there is no tenant_id, and no customer
 * tenant data is referenced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_settings', function (Blueprint $table) {
            $table->id();

            // Brand profile.
            $table->string('brand_name')->default('Greplio');
            $table->string('website_url')->nullable();
            $table->string('positioning')->nullable();
            $table->string('promise')->nullable();
            $table->string('primary_cta')->nullable();
            $table->string('primary_cta_url')->nullable();
            $table->json('audience')->nullable();
            $table->json('tone')->nullable();

            // Social automation.
            $table->boolean('social_automation_enabled')->default(false);
            $table->unsignedSmallInteger('social_frequency_days')->default(3);
            $table->string('social_preferred_time', 5)->default('10:00');
            $table->json('social_enabled_platforms')->nullable();
            $table->string('social_approval_mode')->default('draft_for_review');
            $table->boolean('social_image_generation')->default(true);
            $table->boolean('social_pillar_rotation')->default(true);
            $table->boolean('blog_social_promotion')->default(true);

            // Blog automation.
            $table->boolean('blog_automation_enabled')->default(false);
            $table->unsignedSmallInteger('blog_frequency_days')->default(7);
            $table->string('blog_preferred_time', 5)->default('11:00');
            $table->string('blog_approval_mode')->default('draft_for_review');
            $table->boolean('blog_cover_image')->default(true);

            // Global kill switch + planning state.
            $table->boolean('automation_paused')->default(false);
            $table->string('timezone')->nullable();
            $table->unsignedSmallInteger('duplicate_window_days')->default(30);
            $table->string('utm_campaign')->nullable();
            $table->timestamp('next_social_due_at')->nullable();
            $table->timestamp('next_blog_due_at')->nullable();

            $table->timestamps();
        });

        Schema::create('marketing_content_pillars', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('weight')->default(10);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('marketing_product_facts', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('fact');
            $table->string('source')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('marketing_forbidden_claims', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('claim');
            $table->text('reason')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('marketing_social_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('platform');
            $table->string('team_id')->nullable();
            $table->string('remote_id')->nullable()->unique();
            $table->string('name')->nullable();
            $table->string('handle')->nullable();
            $table->string('avatar_url')->nullable();
            $table->json('channels')->nullable();
            $table->string('status')->default('connected');
            $table->boolean('publishing_enabled')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index('platform');
        });

        Schema::create('marketing_posts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('internal_title');
            $table->text('topic')->nullable();
            $table->foreignId('content_pillar_id')->nullable()->constrained('marketing_content_pillars')->nullOnDelete();
            $table->string('content_type')->nullable();
            $table->string('status')->default('draft');
            $table->string('source')->default('manual');
            $table->foreignId('source_blog_post_id')->nullable()->constrained('blog_posts')->nullOnDelete();
            $table->json('target_platforms')->nullable();
            $table->text('core_copy')->nullable();
            $table->string('cta_text')->nullable();
            $table->text('cta_url')->nullable();
            $table->json('hashtags')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('bundle_post_id')->nullable();
            $table->string('bundle_reference_key')->nullable()->unique();
            $table->string('bundle_status')->nullable();
            $table->string('generation_provider')->nullable();
            $table->string('generation_model')->nullable();
            $table->json('prompt_snapshot')->nullable();
            $table->text('failure_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('scheduled_at');
        });

        Schema::create('marketing_post_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_post_id')->constrained('marketing_posts')->cascadeOnDelete();
            $table->string('platform');
            $table->string('title')->nullable();
            $table->text('text')->nullable();
            $table->text('description')->nullable();
            $table->text('first_comment')->nullable();
            $table->json('payload_json')->nullable();
            $table->string('status')->default('draft');
            $table->string('remote_post_id')->nullable();
            $table->text('remote_url')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['marketing_post_id', 'platform']);
        });

        Schema::create('marketing_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_post_id')->nullable()->constrained('marketing_posts')->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('type')->default('image');
            $table->string('disk')->default('public');
            $table->string('storage_path');
            $table->string('mime')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->text('alt_text')->nullable();
            $table->text('generation_prompt')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('bundle_upload_id')->nullable();
            $table->string('bundle_remote_reference')->nullable();
            $table->string('status')->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('marketing_generation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_post_id')->nullable()->constrained('marketing_posts')->cascadeOnDelete();
            $table->foreignId('blog_post_id')->nullable()->constrained('blog_posts')->nullOnDelete();
            $table->string('task');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('status');
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('context')->nullable();
            $table->timestamps();

            $table->index(['task', 'created_at']);
            $table->index('status');
        });

        Schema::create('marketing_publish_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_post_id')->nullable()->constrained('marketing_posts')->nullOnDelete();
            $table->string('event_type');
            $table->string('dedupe_key')->unique();
            $table->string('remote_post_id')->nullable();
            $table->string('remote_status')->nullable();
            $table->boolean('signature_valid')->default(true);
            $table->json('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('marketing_analytics_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_post_id')->constrained('marketing_posts')->cascadeOnDelete();
            $table->string('platform');
            $table->string('window')->default('24h');
            $table->json('metrics')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamps();

            $table->unique(['marketing_post_id', 'platform', 'window'], 'marketing_analytics_unique_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_analytics_snapshots');
        Schema::dropIfExists('marketing_publish_events');
        Schema::dropIfExists('marketing_generation_runs');
        Schema::dropIfExists('marketing_media');
        Schema::dropIfExists('marketing_post_variants');
        Schema::dropIfExists('marketing_posts');
        Schema::dropIfExists('marketing_social_accounts');
        Schema::dropIfExists('marketing_forbidden_claims');
        Schema::dropIfExists('marketing_product_facts');
        Schema::dropIfExists('marketing_content_pillars');
        Schema::dropIfExists('marketing_settings');
    }
};
