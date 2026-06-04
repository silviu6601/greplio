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
        Schema::table('weekly_reports', function (Blueprint $table) {
            $table->string('period_type')->default('weekly')->after('tenant_id');
            $table->string('location_scope')->default('all')->after('period_end');
            $table->json('location_ids')->nullable()->after('location_scope');
            $table->string('location_scope_key')->default('all')->after('location_ids');

            $table->dropUnique(['tenant_id', 'period_start', 'period_end']);
            $table->index('period_type');
            $table->index('location_scope');
            $table->unique([
                'tenant_id',
                'period_type',
                'period_start',
                'period_end',
                'location_scope_key',
            ], 'weekly_reports_unique_scope');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('weekly_reports', function (Blueprint $table) {
            $table->dropUnique('weekly_reports_unique_scope');
            $table->dropIndex(['period_type']);
            $table->dropIndex(['location_scope']);
            $table->dropColumn([
                'period_type',
                'location_scope',
                'location_ids',
                'location_scope_key',
            ]);
            $table->unique(['tenant_id', 'period_start', 'period_end']);
        });
    }
};
