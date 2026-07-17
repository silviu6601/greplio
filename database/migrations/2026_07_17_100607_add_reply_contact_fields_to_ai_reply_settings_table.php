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
        Schema::table('ai_reply_settings', function (Blueprint $table) {
            $table->string('reply_contact_email')->nullable()->after('approved_phrases');
            $table->string('reply_contact_phone')->nullable()->after('reply_contact_email');
            $table->string('reply_contact_label')->nullable()->default('management team')->after('reply_contact_phone');
            $table->boolean('offline_resolution_enabled')->default(true)->after('reply_contact_label');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_reply_settings', function (Blueprint $table) {
            $table->dropColumn(['reply_contact_email', 'reply_contact_phone', 'reply_contact_label', 'offline_resolution_enabled']);
        });
    }
};
