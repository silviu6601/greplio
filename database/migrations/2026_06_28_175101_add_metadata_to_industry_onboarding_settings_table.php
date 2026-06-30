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
        if (Schema::hasColumn('industry_onboarding_settings', 'metadata')) {
            return;
        }

        Schema::table('industry_onboarding_settings', function (Blueprint $table): void {
            $table->json('metadata')->nullable()->after('applied_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('industry_onboarding_settings', 'metadata')) {
            return;
        }

        Schema::table('industry_onboarding_settings', function (Blueprint $table): void {
            $table->dropColumn('metadata');
        });
    }
};
