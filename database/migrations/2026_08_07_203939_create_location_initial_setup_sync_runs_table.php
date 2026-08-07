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
        Schema::create('location_initial_setup_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable();
            $table->foreignId('location_id');
            $table->string('trigger_source')->default('manual');
            $table->string('status')->default('started');
            $table->boolean('dry_run')->default(false);
            $table->unsignedInteger('dispatched_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('duplicate_skipped_count')->default(0);
            $table->json('blocking_issues')->nullable();
            $table->json('dispatched_steps')->nullable();
            $table->json('skipped_steps')->nullable();
            $table->json('duplicate_skipped_steps')->nullable();
            $table->json('warnings')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_initial_setup_sync_runs');
    }
};
