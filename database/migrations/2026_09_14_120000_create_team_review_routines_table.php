<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 24H.4 — per-location opt-in for the lightweight team review routine.
 *
 * Minimal tenant-scoped storage: one row per location. Reminder delivery itself
 * reuses the canonical alert/notification pipeline, so no delivery schema is
 * added here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_review_routines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_review_routines');
    }
};
