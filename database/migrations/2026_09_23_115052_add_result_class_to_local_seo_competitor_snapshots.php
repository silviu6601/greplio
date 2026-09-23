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
        Schema::table('local_seo_competitor_snapshots', function (Blueprint $table) {
            Schema::table('local_seo_competitor_snapshots', function (Blueprint $table): void {
                /* Step 36B.1 — truthful fetch outcome (success, no_match, identity_rejected, …). */
                $table->string('result_class')->nullable()->after('provider_status');
            });
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('local_seo_competitor_snapshots', function (Blueprint $table) {
            //
        });
    }
};
