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
        Schema::table('locations', function (Blueprint $table) {
            $table->string('bundle_team_id')->nullable()->unique();
            $table->string('google_account_id')->nullable();
            $table->string('google_location_id')->nullable();
            $table->string('google_location_name')->nullable();
            $table->string('google_location_address')->nullable();
            $table->string('google_connection_status')->default('not_connected');
            $table->timestamp('google_connected_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropUnique(['bundle_team_id']);
            $table->dropColumn([
                'bundle_team_id',
                'google_account_id',
                'google_location_id',
                'google_location_name',
                'google_location_address',
                'google_connection_status',
                'google_connected_at',
            ]);
        });
    }
};
