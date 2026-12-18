<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_actions', function (Blueprint $table) {
            $table->foreignId('growth_opportunity_id')->nullable()->after('business_growth_plan_id')->constrained('growth_opportunities')->nullOnDelete();
            $table->string('source_opportunity_version', 64)->nullable()->after('growth_opportunity_id');
            $table->string('source_evidence_fingerprint', 64)->nullable()->after('source_opportunity_version');
        });
    }

    public function down(): void
    {
        Schema::table('business_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('growth_opportunity_id');
            $table->dropColumn(['source_opportunity_version', 'source_evidence_fingerprint']);
        });
    }
};
