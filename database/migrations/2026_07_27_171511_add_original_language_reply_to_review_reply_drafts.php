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
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->text('original_language_reply_text')->nullable()->after('draft_text');
            $table->string('review_language_code', 10)->nullable()->after('original_language_reply_text');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->dropColumn(['original_language_reply_text', 'review_language_code']);
        });
    }
};
