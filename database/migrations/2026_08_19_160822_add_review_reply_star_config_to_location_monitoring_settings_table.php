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
        Schema::table('location_monitoring_settings', function (Blueprint $table) {
            $table->json('approval_required_ratings')->nullable()->after('review_reply_mode');
            $table->json('magic_link_ratings')->nullable()->after('approval_required_ratings');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('location_monitoring_settings', function (Blueprint $table) {
            $table->dropColumn(['approval_required_ratings', 'magic_link_ratings']);
        });
    }
};
