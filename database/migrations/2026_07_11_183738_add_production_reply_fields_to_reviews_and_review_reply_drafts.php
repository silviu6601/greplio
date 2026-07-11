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
        Schema::table('reviews', function (Blueprint $table) {
            $table->string('displayed_review_text_language')->nullable()->after('original_language');
            $table->string('provider_review_language')->nullable()->after('displayed_review_text_language');
            $table->boolean('provider_text_was_translated')->nullable()->after('provider_review_language');
            $table->string('reply_language')->nullable()->after('provider_text_was_translated');
            $table->string('reply_language_source')->nullable()->after('reply_language');
            $table->boolean('language_metadata_conflict')->nullable()->after('reply_language_source');
        });

        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->boolean('requires_human_escalation')->default(false)->after('requires_approval');
            $table->string('escalation_reason')->nullable()->after('requires_human_escalation');
            $table->timestamp('escalation_detected_at')->nullable()->after('escalation_reason');
            $table->string('escalation_source')->nullable()->after('escalation_detected_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->dropColumn(['requires_human_escalation', 'escalation_reason', 'escalation_detected_at', 'escalation_source']);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn(['displayed_review_text_language', 'provider_review_language', 'provider_text_was_translated', 'reply_language', 'reply_language_source', 'language_metadata_conflict']);
        });
    }
};
