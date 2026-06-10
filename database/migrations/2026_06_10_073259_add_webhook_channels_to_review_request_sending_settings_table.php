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
        Schema::table('review_request_sending_settings', function (Blueprint $table): void {
            $table->boolean('slack_enabled')->default(false)->after('sms_enabled');
            $table->text('slack_webhook_url_encrypted')->nullable()->after('slack_enabled');
            $table->boolean('teams_enabled')->default(false)->after('slack_webhook_url_encrypted');
            $table->text('teams_webhook_url_encrypted')->nullable()->after('teams_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_sending_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'slack_enabled',
                'slack_webhook_url_encrypted',
                'teams_enabled',
                'teams_webhook_url_encrypted',
            ]);
        });
    }
};
