<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 34B — the internal refresh record for the Content Ideas pool.
 *
 * It remembers the outcome of the last completed analysis per location so an
 * unchanged context (including an intentional MONITORING result) is reused
 * instead of re-generated, and a failed run stays visible to the scheduler.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_idea_refresh_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->unique();
            $table->string('status')->default('pending');
            $table->string('prompt_version')->nullable();
            $table->string('context_fingerprint', 64)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_idea_refresh_states');
    }
};
