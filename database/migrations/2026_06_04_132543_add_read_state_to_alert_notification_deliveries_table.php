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
        Schema::table('alert_notification_deliveries', function (Blueprint $table) {
            $table->timestamp('read_at')->nullable()->after('sent_at');
            $table->timestamp('dismissed_at')->nullable()->after('read_at');

            $table->index(['tenant_id', 'channel', 'read_at'], 'alert_delivery_tenant_channel_read_idx');
            $table->index(['tenant_id', 'channel', 'dismissed_at'], 'alert_delivery_tenant_channel_dismissed_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('alert_notification_deliveries', function (Blueprint $table) {
            $table->dropIndex('alert_delivery_tenant_channel_read_idx');
            $table->dropIndex('alert_delivery_tenant_channel_dismissed_idx');
            $table->dropColumn(['read_at', 'dismissed_at']);
        });
    }
};
