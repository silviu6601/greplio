<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table): void {
            $table->text('post_image_url')->nullable()->after('suggested_photo_brief');
            $table->string('post_image_path')->nullable()->after('post_image_url');
            $table->string('post_image_alt')->nullable()->after('post_image_path');
            $table->string('publish_status')->nullable()->after('post_image_alt');
            $table->string('provider_post_id')->nullable()->after('publish_status');
            $table->timestamp('publish_attempted_at')->nullable()->after('provider_post_id');
            $table->timestamp('provider_confirmed_at')->nullable()->after('publish_attempted_at');
            $table->timestamp('published_at')->nullable()->after('provider_confirmed_at');
            $table->text('provider_rejected_reason')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table): void {
            $table->dropColumn([
                'post_image_url',
                'post_image_path',
                'post_image_alt',
                'publish_status',
                'provider_post_id',
                'publish_attempted_at',
                'provider_confirmed_at',
                'published_at',
                'provider_rejected_reason',
            ]);
        });
    }
};
