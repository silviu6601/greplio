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
        Schema::create('location_monitoring_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('location_id')->constrained()->onDelete('cascade');
            $table->boolean('reviews_monitoring_enabled')->default(true);
            $table->boolean('business_profile_monitoring_enabled')->default(true);
            $table->string('review_sync_frequency')->default('daily');
            $table->string('profile_sync_frequency')->default('daily');
            $table->unsignedSmallInteger('review_depth')->default(10);
            $table->boolean('new_review_alerts_enabled')->default(true);
            $table->boolean('alert_on_new_risky_reviews_enabled')->default(true);
            $table->unsignedSmallInteger('alert_on_unanswered_reviews_after_hours')->default(24);
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'reviews_monitoring_enabled'], 'lms_tenant_reviews_enabled_idx');
            $table->index(['tenant_id', 'business_profile_monitoring_enabled'], 'lms_tenant_profiles_enabled_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_monitoring_settings');
    }
};
