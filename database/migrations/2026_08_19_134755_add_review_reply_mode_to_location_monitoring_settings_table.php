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
            $table->string('review_reply_mode')->default('manual_only')->after('alert_on_unanswered_reviews_after_hours');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('location_monitoring_settings', function (Blueprint $table) {
            $table->dropColumn('review_reply_mode');
        });
    }
};
