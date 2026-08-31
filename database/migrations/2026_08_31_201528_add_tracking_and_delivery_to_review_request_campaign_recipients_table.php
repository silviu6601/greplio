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
        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->string('tracking_token', 64)->nullable()->unique()->after('unsubscribed_at');
            $table->timestamp('clicked_at')->nullable()->after('tracking_token');
            $table->unsignedInteger('click_count')->default(0)->after('clicked_at');
            $table->string('provider_message_id', 255)->nullable()->after('click_count');
            $table->string('delivery_state', 20)->nullable()->after('provider_message_id');
            $table->timestamp('provider_state_at')->nullable()->after('delivery_state');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_campaign_recipients', function (Blueprint $table) {
            $table->dropUnique(['tracking_token']);
            $table->dropColumn([
                'tracking_token',
                'clicked_at',
                'click_count',
                'provider_message_id',
                'delivery_state',
                'provider_state_at',
            ]);
        });
    }
};
