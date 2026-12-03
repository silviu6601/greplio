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
        Schema::table('profile_audits', function (Blueprint $table) {
            $table->json('service_opportunities')->nullable();
            $table->json('attribute_opportunities')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profile_audits', function (Blueprint $table) {
            $table->dropColumn(['service_opportunities', 'attribute_opportunities']);
        });
    }
};
