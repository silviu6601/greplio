<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->string('business_fit')->nullable()->after('default_queue_hidden_reason');
            $table->unsignedTinyInteger('business_fit_score')->default(0)->after('business_fit');
            $table->json('business_fit_reasons')->nullable()->after('business_fit_score');
            $table->json('business_fit_warnings')->nullable()->after('business_fit_reasons');
            $table->string('suggested_angle')->nullable()->after('business_fit_warnings');
            $table->string('blocked_reason')->nullable()->after('suggested_angle');
            $table->string('owner_action')->nullable()->after('blocked_reason');
            $table->string('owner_next_step')->nullable()->after('owner_action');
            $table->string('owner_explanation')->nullable()->after('owner_next_step');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->dropColumn([
                'business_fit',
                'business_fit_score',
                'business_fit_reasons',
                'business_fit_warnings',
                'suggested_angle',
                'blocked_reason',
                'owner_action',
                'owner_next_step',
                'owner_explanation',
            ]);
        });
    }
};
