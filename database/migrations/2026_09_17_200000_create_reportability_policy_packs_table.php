<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 27A.1 — immutable reportability policy snapshots.
     *
     * A benchmark must analyse every review against exactly one frozen policy
     * pack. The row is written once and never updated: clearing caches or
     * re-running the corpus can therefore not rotate the pack mid-run.
     */
    public function up(): void
    {
        Schema::create('reportability_policy_packs', function (Blueprint $table) {
            $table->id();
            $table->string('version')->unique();
            $table->string('hash', 64)->unique();
            $table->string('category_version', 64);
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamp('frozen_at');
            $table->string('source_status');
            $table->json('official_sources');
            $table->json('categories');
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reportability_policy_packs');
    }
};
