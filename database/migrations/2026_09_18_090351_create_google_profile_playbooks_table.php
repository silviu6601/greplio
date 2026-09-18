<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 28A — immutable Google Profile Optimization Playbook snapshots.
     *
     * One row is frozen per refresh and never updated, so a shadow run always
     * analyses every location against exactly one structured playbook version.
     */
    public function up(): void
    {
        Schema::create('google_profile_playbooks', function (Blueprint $table) {
            $table->id();
            $table->string('version')->unique();
            $table->string('hash', 64)->unique();
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamp('frozen_at');
            $table->string('source_status');
            $table->json('official_sources');
            $table->json('sections');
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_profile_playbooks');
    }
};
