<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->json('prepared_work')->nullable()->after('search_intelligence');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn('prepared_work');
        });
    }
};
