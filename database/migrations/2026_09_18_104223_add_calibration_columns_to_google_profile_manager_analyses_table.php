<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 28A.1 — the KISS calibration: the shipped plan is one top action
     * plus at most three next actions, so the lower-priority findings and the
     * other-workflow context signals are stored separately instead of becoming
     * equal customer tasks.
     */
    public function up(): void
    {
        Schema::table('google_profile_manager_analyses', function (Blueprint $table) {
            $table->json('deferred_actions')->nullable()->after('other_actions');
            $table->json('context_signals')->nullable()->after('deferred_actions');
        });
    }

    public function down(): void
    {
        Schema::table('google_profile_manager_analyses', function (Blueprint $table) {
            $table->dropColumn(['deferred_actions', 'context_signals']);
        });
    }
};
