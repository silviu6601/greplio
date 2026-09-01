<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reputation_source_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('external_location_id');
            $table->string('external_url')->nullable();
            $table->string('status')->default('not_configured');
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'location_id', 'source'], 'rsl_tenant_location_source');
            $table->index(['tenant_id', 'source', 'status'], 'rsl_tenant_source_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reputation_source_locations');
    }
};
