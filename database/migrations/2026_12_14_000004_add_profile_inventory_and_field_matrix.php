<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table): void {
            $table->json('service_inventory')->nullable()->after('coverage_summary');
            $table->json('profile_field_matrix')->nullable()->after('service_inventory');
        });

        Schema::table('profile_audits', function (Blueprint $table): void {
            $table->json('service_inventory')->nullable()->after('coverage_summary');
            $table->json('profile_field_matrix')->nullable()->after('service_inventory');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table): void {
            $table->dropColumn(['service_inventory', 'profile_field_matrix']);
        });

        Schema::table('profile_audits', function (Blueprint $table): void {
            $table->dropColumn(['service_inventory', 'profile_field_matrix']);
        });
    }
};
