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
            if (! Schema::hasColumn('reviews', 'owner_answer')) {
                $table->text('owner_answer')->nullable()->after('owner_reply_text');
            }

            if (! Schema::hasColumn('reviews', 'original_owner_answer')) {
                $table->text('original_owner_answer')->nullable()->after('owner_answer');
            }

            if (! Schema::hasColumn('reviews', 'owner_answered_at')) {
                $table->timestamp('owner_answered_at')->nullable()->after('owner_replied_at');
            }

            if (! Schema::hasColumn('reviews', 'has_owner_answer')) {
                $table->boolean('has_owner_answer')->default(false)->index()->after('is_answered');
            }

            if (! Schema::hasColumn('reviews', 'local_guide')) {
                $table->boolean('local_guide')->nullable()->after('has_owner_answer');
            }

            if (! Schema::hasColumn('reviews', 'reviewer_reviews_count')) {
                $table->unsignedInteger('reviewer_reviews_count')->nullable()->after('local_guide');
            }

            if (! Schema::hasColumn('reviews', 'reviewer_photos_count')) {
                $table->unsignedInteger('reviewer_photos_count')->nullable()->after('reviewer_reviews_count');
            }

            if (! Schema::hasColumn('reviews', 'images_count')) {
                $table->unsignedInteger('images_count')->default(0)->after('reviewer_photos_count');
            }

            if (! Schema::hasColumn('reviews', 'source_payload_hash')) {
                $table->string('source_payload_hash')->nullable()->index()->after('images_count');
            }

            if (! Schema::hasColumn('reviews', 'source_synced_at')) {
                $table->timestamp('source_synced_at')->nullable()->index()->after('source_payload_hash');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            foreach ([
                'owner_answer',
                'original_owner_answer',
                'owner_answered_at',
                'has_owner_answer',
                'local_guide',
                'reviewer_reviews_count',
                'reviewer_photos_count',
                'images_count',
                'source_payload_hash',
                'source_synced_at',
            ] as $column) {
                if (Schema::hasColumn('reviews', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
