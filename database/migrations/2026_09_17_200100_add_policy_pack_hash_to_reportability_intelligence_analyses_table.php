<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 27A.1 — every shadow analysis records the exact frozen policy pack
     * hash alongside its version, so the benchmark can prove that one and only
     * one policy snapshot was used for the whole corpus.
     */
    public function up(): void
    {
        Schema::table('reportability_intelligence_analyses', function (Blueprint $table) {
            $table->string('policy_pack_hash', 64)->nullable()->after('policy_pack_version');
        });
    }

    public function down(): void
    {
        Schema::table('reportability_intelligence_analyses', function (Blueprint $table) {
            $table->dropColumn('policy_pack_hash');
        });
    }
};
