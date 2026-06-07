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
            $table->string('publish_status')->nullable()->default(null)->after('rejection_reason')->index();
            $table->timestamp('approved_for_publish_at')->nullable()->after('publish_status');
            $table->foreignId('approved_for_publish_by')->nullable()->after('approved_for_publish_at')->constrained('users')->nullOnDelete();
            $table->string('publish_blocked_reason')->nullable()->after('approved_for_publish_by');
            $table->timestamp('published_at')->nullable()->after('publish_blocked_reason');
            $table->foreignId('published_by')->nullable()->after('published_at')->constrained('users')->nullOnDelete();
            $table->string('external_publish_reference')->nullable()->after('published_by');
            $table->json('publish_metadata')->nullable()->after('external_publish_reference');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->dropForeign(['approved_for_publish_by']);
            $table->dropForeign(['published_by']);
            $table->dropColumn([
                'publish_status',
                'approved_for_publish_at',
                'approved_for_publish_by',
                'publish_blocked_reason',
                'published_at',
                'published_by',
                'external_publish_reference',
                'publish_metadata',
            ]);
        });
    }
};
