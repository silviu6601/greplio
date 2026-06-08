<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table) {
            $table->string('suggested_post_title')->nullable()->after('summary');
            $table->text('suggested_post_short_text')->nullable()->after('suggested_post_text');
            $table->longText('suggested_article_text')->nullable()->after('suggested_post_short_text');
            $table->json('suggested_hashtags')->nullable()->after('suggested_keywords');
            $table->json('suggested_local_keywords')->nullable()->after('suggested_hashtags');
            $table->text('suggested_alt_text')->nullable()->after('suggested_photo_brief');
            $table->date('suggested_posting_date')->nullable()->after('suggested_timing');
            $table->string('suggested_posting_time')->nullable()->after('suggested_posting_date');
            $table->unsignedTinyInteger('seo_score')->nullable()->after('suggested_posting_time');
            $table->json('seo_notes')->nullable()->after('seo_score');
            $table->json('compliance_warnings')->nullable()->after('seo_notes');

            $table->index(['tenant_id', 'suggested_posting_date'], 'locseo_sugg_post_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table) {
            $table->dropIndex('locseo_sugg_post_date_idx');
            $table->dropColumn([
                'suggested_post_title',
                'suggested_post_short_text',
                'suggested_article_text',
                'suggested_hashtags',
                'suggested_local_keywords',
                'suggested_alt_text',
                'suggested_posting_date',
                'suggested_posting_time',
                'seo_score',
                'seo_notes',
                'compliance_warnings',
            ]);
        });
    }
};
