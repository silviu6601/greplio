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
        Schema::create('review_provider_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('greplio_review_id')->nullable()->constrained('reviews')->nullOnDelete();
            $table->foreignId('bundle_review_import_run_id')->nullable()->constrained('bundle_review_import_runs')->nullOnDelete();
            $table->foreignId('provider_workspace_id')->nullable()->constrained('social_workspaces')->nullOnDelete();
            $table->string('provider')->default('bundlesocial');
            $table->string('provider_team_id')->nullable();
            $table->string('provider_social_account_id')->nullable();
            $table->string('provider_review_id');
            $table->string('external_review_id');
            $table->string('external_destination_id')->nullable();
            $table->string('verification_method')->default('EXACT');
            $table->timestamp('verified_at')->nullable();
            $table->string('status')->default('eligible');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_team_id', 'provider_review_id'], 'rpm_provider_review_unique');
            $table->unique(['tenant_id', 'location_id', 'provider', 'external_review_id'], 'rpm_location_external_review_unique');
            $table->index(['tenant_id', 'status']);
            $table->index('external_review_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_provider_mappings');
    }
};
