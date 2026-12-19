<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40)->default('bundle_social');
            $table->string('provider_review_id')->nullable();
            $table->string('external_review_id');
            $table->string('social_account_id')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('text')->nullable();
            $table->string('language', 16)->nullable();
            $table->string('reviewer_display_name')->nullable();
            $table->string('reviewer_profile_photo_url')->nullable();
            $table->timestamp('review_created_at')->nullable();
            $table->timestamp('review_updated_at')->nullable();
            $table->text('owner_reply')->nullable();
            $table->timestamp('owner_reply_updated_at')->nullable();
            $table->string('review_reply_state', 40)->nullable();
            $table->string('content_hash', 64)->nullable();

            $table->text('suggested_reply')->nullable();
            $table->string('suggested_reply_language', 16)->nullable();
            $table->string('suggested_reply_hash', 64)->nullable();
            $table->string('reply_status', 40)->default('unanswered');
            $table->text('approved_reply')->nullable();
            $table->string('approved_reply_hash', 64)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('provider_request_id')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            $table->boolean('attention_required')->default(false);
            $table->string('sensitivity', 40)->default('routine');
            $table->json('evidence')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'external_review_id'], 'business_reviews_tenant_location_external_unique');
            $table->index(['tenant_id', 'location_id', 'reply_status'], 'business_reviews_inbox_index');
            $table->index(['tenant_id', 'location_id', 'rating'], 'business_reviews_rating_index');
            $table->index(['tenant_id', 'location_id', 'review_created_at'], 'business_reviews_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_reviews');
    }
};
