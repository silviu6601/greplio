<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->json('search_demand')->nullable()->after('google_search_keywords');
            $table->json('management_plan')->nullable()->after('search_demand');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn(['search_demand', 'management_plan']);
        });
    }
};
