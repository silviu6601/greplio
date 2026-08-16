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
        Schema::table('social_workspaces', function (Blueprint $table) {
            $table->unique(
                ['location_id', 'provider_slug', 'role'],
                'sw_location_provider_role_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('social_workspaces', function (Blueprint $table) {
            $table->dropUnique('sw_location_provider_role_unique');
        });
    }
};
