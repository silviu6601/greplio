<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 29A — one persistent Content Idea per content opportunity.
     *
     * The stable identity is tenant + location + idea_key, so refreshed
     * opportunity intelligence updates the existing row instead of adding a
     * duplicate. Used and dismissed rows stay as history so the same concept
     * does not immediately return.
     */
    public function up(): void
    {
        Schema::create('content_ideas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('idea_key');
            $table->string('status')->default('post_next')->index();
            $table->string('freshness')->nullable();
            $table->string('title');
            $table->text('why_now');
            $table->text('content_angle');
            $table->json('key_points')->nullable();
            $table->text('suggested_visual')->nullable();
            $table->json('evidence_basis')->nullable();
            $table->string('prompt_version')->nullable();
            $table->string('context_fingerprint', 64)->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedBigInteger('prepared_as_post_id')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->string('retired_reason')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->string('dismissed_reason')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'idea_key'], 'content_ideas_tenant_location_key_unique');
            $table->index(['tenant_id', 'location_id', 'status'], 'content_ideas_tenant_location_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_ideas');
    }
};
