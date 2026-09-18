<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 28B.1.1 — verification provenance for each issue.
     *
     * The deterministic predicate result is persisted so the drawer can explain
     * what Greplio checked, when, from which fact source and with what result.
     */
    public function up(): void
    {
        Schema::table('google_profile_health_issues', function (Blueprint $table) {
            $table->json('verification')->nullable()->after('plan_provenance');
        });
    }

    public function down(): void
    {
        Schema::table('google_profile_health_issues', function (Blueprint $table) {
            $table->dropColumn('verification');
        });
    }
};
