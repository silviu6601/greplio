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
        Schema::create('bundle_review_import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('social_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('social_destination_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider')->default('bundlesocial');
            $table->string('external_team_id')->nullable();
            $table->string('provider_social_account_id')->nullable();
            $table->string('provider_import_id')->unique();
            $table->string('external_destination_id')->nullable();
            $table->unsignedInteger('requested_count')->default(0);
            $table->unsignedInteger('reviews_imported')->default(0);
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->timestamp('rate_limit_reset_at')->nullable();
            $table->unsignedInteger('quota_limit')->nullable();
            $table->unsignedInteger('quota_remaining')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['location_id', 'status']);
            $table->index(['provider_social_account_id', 'created_at'], 'bir_social_account_created_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bundle_review_import_runs');
    }
};
