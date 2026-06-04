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
            $table->string('formatted_address')->nullable()->after('address_line_2');
            $table->decimal('latitude', 10, 7)->nullable()->after('timezone');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->text('google_maps_url')->nullable()->after('longitude');
            $table->json('address_components')->nullable()->after('google_maps_url');

            $table->index(['tenant_id', 'latitude', 'longitude'], 'locations_tenant_coordinates_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropIndex('locations_tenant_coordinates_idx');
            $table->dropColumn([
                'formatted_address',
                'latitude',
                'longitude',
                'google_maps_url',
                'address_components',
            ]);
        });
    }
};
