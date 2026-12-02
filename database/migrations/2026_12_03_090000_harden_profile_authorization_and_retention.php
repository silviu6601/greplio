<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_actions', function (Blueprint $table) {
            $table->unsignedInteger('proposal_version')->default(1)->after('field_key');
            $table->string('authorization_fingerprint', 64)->nullable()->after('authorized_at');
        });

        foreach (['business_assessments', 'business_growth_plans', 'business_actions', 'ai_executions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->timestamp('retention_expires_at')->nullable()->after('created_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['ai_executions', 'business_actions', 'business_growth_plans', 'business_assessments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('retention_expires_at');
            });
        }

        Schema::table('business_actions', function (Blueprint $table) {
            $table->dropColumn(['proposal_version', 'authorization_fingerprint']);
        });
    }
};
