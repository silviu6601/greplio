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
        Schema::table('profile_audits', function (Blueprint $table) {
            $table->string('registry_version', 64)->nullable()->after('capability_matrix');
            $table->json('coverage_summary')->nullable()->after('registry_version');
            $table->json('coverage_ledger')->nullable()->after('coverage_summary');
            $table->json('section_analysis')->nullable()->after('coverage_ledger');
            $table->json('semantic_opportunities')->nullable()->after('section_analysis');
            $table->json('evidence_graph')->nullable()->after('semantic_opportunities');
            $table->json('website_evidence')->nullable()->after('evidence_graph');
        });

        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->string('registry_version', 64)->nullable()->after('business_snapshot');
            $table->json('coverage_summary')->nullable()->after('registry_version');
            $table->json('section_analysis')->nullable()->after('coverage_summary');
            $table->json('evidence_graph')->nullable()->after('section_analysis');
            $table->json('website_evidence')->nullable()->after('evidence_graph');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn([
                'registry_version',
                'coverage_summary',
                'section_analysis',
                'evidence_graph',
                'website_evidence',
            ]);
        });

        Schema::table('profile_audits', function (Blueprint $table) {
            $table->dropColumn([
                'registry_version',
                'coverage_summary',
                'coverage_ledger',
                'section_analysis',
                'semantic_opportunities',
                'evidence_graph',
                'website_evidence',
            ]);
        });
    }
};
