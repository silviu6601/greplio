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
        Schema::table('review_risk_alerts', function (Blueprint $table) {
            $table->string('status')->default('open')->index()->after('matched_keyword');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_risk_alerts', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
