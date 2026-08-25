<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table): void {
            $table->string('post_source')->nullable()->after('post_image_alt');
            $table->unsignedBigInteger('post_source_record_id')->nullable()->after('post_source');
            $table->string('post_type')->nullable()->after('post_source_record_id');
            $table->string('cta_type')->nullable()->after('post_type');
            $table->string('cta_url')->nullable()->after('cta_type');
            $table->string('event_title')->nullable()->after('cta_url');
            $table->date('event_start_date')->nullable()->after('event_title');
            $table->date('event_end_date')->nullable()->after('event_start_date');
            $table->string('offer_coupon_code')->nullable()->after('event_end_date');
            $table->string('offer_redeem_online_url')->nullable()->after('offer_coupon_code');
            $table->string('offer_terms_conditions')->nullable()->after('offer_redeem_online_url');
            $table->string('language_code')->nullable()->after('offer_terms_conditions');
            $table->timestamp('scheduled_for')->nullable()->after('language_code');
            $table->string('bundle_upload_id')->nullable()->after('scheduled_for');
            $table->string('bundle_media_url')->nullable()->after('bundle_upload_id');
            $table->string('generated_image_path')->nullable()->after('bundle_media_url');
            $table->unsignedInteger('reconcile_attempts')->default(0)->after('generated_image_path');
            $table->timestamp('next_reconcile_at')->nullable()->after('reconcile_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table): void {
            $table->dropColumn([
                'post_source',
                'post_source_record_id',
                'post_type',
                'cta_type',
                'cta_url',
                'event_title',
                'event_start_date',
                'event_end_date',
                'offer_coupon_code',
                'offer_redeem_online_url',
                'offer_terms_conditions',
                'language_code',
                'scheduled_for',
                'bundle_upload_id',
                'bundle_media_url',
                'generated_image_path',
                'reconcile_attempts',
                'next_reconcile_at',
            ]);
        });
    }
};
