<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('free_audit_connections', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->after('team_id')->constrained('tenants')->nullOnDelete();
            $table->foreignId('location_id')->nullable()->after('tenant_id')->constrained('locations')->nullOnDelete();
            $table->string('claimed_business_name')->nullable()->after('location_id');
        });
    }

    public function down(): void
    {
        Schema::table('free_audit_connections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('location_id');
            $table->dropConstrainedForeignId('tenant_id');
            $table->dropColumn('claimed_business_name');
        });
    }
};
