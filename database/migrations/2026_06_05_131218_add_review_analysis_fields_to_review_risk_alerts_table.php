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
            $table->foreignId('review_analysis_result_id')->nullable()->after('review_id')->constrained()->nullOnDelete();
            $table->string('risk_level')->nullable()->after('risk_score')->index();
            $table->string('sentiment')->nullable()->after('risk_level')->index();
            $table->json('topics')->nullable()->after('sentiment');
            $table->json('complaint_categories')->nullable()->after('topics');
            $table->string('recommended_action')->nullable()->after('complaint_categories')->index();
            $table->text('summary')->nullable()->after('recommended_action');
            $table->timestamp('detected_at')->nullable()->after('summary')->index();
            $table->timestamp('resolved_at')->nullable()->after('detected_at');

            $table->index('review_analysis_result_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_risk_alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('review_analysis_result_id');
            $table->dropColumn([
                'risk_level',
                'sentiment',
                'topics',
                'complaint_categories',
                'recommended_action',
                'summary',
                'detected_at',
                'resolved_at',
            ]);
        });
    }
};
