<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->unsignedTinyInteger('readiness_score')->nullable()->after('progress');
            $table->unsignedSmallInteger('readiness_score_methodology')->nullable()->after('readiness_score');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn(['readiness_score', 'readiness_score_methodology']);
        });
    }
};
