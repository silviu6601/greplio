<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->json('search_intelligence')->nullable()->after('search_demand');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn('search_intelligence');
        });
    }
};
