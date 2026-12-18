<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('growth_opportunities', function (Blueprint $table) {
            $table->string('scope_key', 128)->nullable()->after('location_id');
            $table->string('snapshot_id', 64)->nullable()->after('opportunity_key');
            $table->unsignedInteger('rules_version')->default(1)->after('snapshot_id');
            $table->timestamp('generated_at')->nullable()->after('rules_version');
            $table->string('evidence_fingerprint', 64)->nullable()->after('generated_at');
            $table->string('opportunity_category', 32)->nullable()->after('type');
            $table->decimal('evidence_coverage', 5, 2)->nullable()->after('score_breakdown');
        });

        // Older public rows had no owner scope. Give each one a stable,
        // report-scoped key so repeated generation still deduplicates while
        // separate tenants can never share or reassign a row.
        DB::table('growth_opportunities')
            ->whereNull('scope_key')
            ->orderBy('id')
            ->eachById(function (object $row): void {
                $scope = $row->location_id !== null
                    ? 'location:'.$row->location_id
                    : ($row->tenant_id !== null
                        ? 'tenant:'.$row->tenant_id
                        : 'report:'.$row->prospect_report_id.':'.$row->business_key);

                DB::table('growth_opportunities')->where('id', $row->id)->update(['scope_key' => $scope]);
            });

        Schema::table('growth_opportunities', function (Blueprint $table) {
            $table->dropUnique(['business_key', 'opportunity_key']);
            $table->unique(['business_key', 'opportunity_key', 'scope_key'], 'go_business_opportunity_scope_unique');
            $table->index(['scope_key', 'lifecycle_state'], 'go_scope_lifecycle_index');
            $table->index(['snapshot_id'], 'go_snapshot_index');
        });
    }

    public function down(): void
    {
        Schema::table('growth_opportunities', function (Blueprint $table) {
            $table->dropUnique('go_business_opportunity_scope_unique');
            $table->dropIndex('go_scope_lifecycle_index');
            $table->dropIndex('go_snapshot_index');
            $table->unique(['business_key', 'opportunity_key']);
            $table->dropColumn([
                'scope_key',
                'snapshot_id',
                'rules_version',
                'generated_at',
                'evidence_fingerprint',
                'opportunity_category',
                'evidence_coverage',
            ]);
        });
    }
};
