<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_issues', function (Blueprint $table) {
            $table->json('evidence_sources')->nullable()->after('metadata');
        });
    }

    public function down(): void
    {
        Schema::table('business_issues', function (Blueprint $table) {
            $table->dropColumn('evidence_sources');
        });
    }
};
