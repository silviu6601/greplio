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
        Schema::table('business_actions', function (Blueprint $table) {
            $table->string('field_key')->nullable()->after('registry_key');
            $table->json('current_value')->nullable()->after('purpose');
            $table->json('proposed_value')->nullable()->after('current_value');
            $table->json('execution_contract')->nullable()->after('allowed_operation');
            $table->foreignId('authorization_request_id')->nullable()->after('business_growth_plan_id')->constrained('business_requests')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->after('authorization_request_id')->constrained('users')->nullOnDelete();
            $table->timestamp('authorized_at')->nullable()->after('approved_by');
            $table->string('execution_status')->nullable()->after('status');
            $table->string('current_value_hash', 64)->nullable()->after('execution_status');
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();

            $table->index(['location_id', 'execution_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('business_actions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('authorization_request_id');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn([
                'field_key',
                'current_value',
                'proposed_value',
                'execution_contract',
                'authorized_at',
                'execution_status',
                'current_value_hash',
                'executed_at',
                'verified_at',
                'failure_code',
                'failure_message',
            ]);
        });
    }
};
