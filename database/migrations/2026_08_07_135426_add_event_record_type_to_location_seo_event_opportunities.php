<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->string('event_record_type')->nullable()->after('opportunity_kind');
            $table->unsignedBigInteger('parent_source_opportunity_id')->nullable()->after('event_record_type');
            $table->string('owner_action_v2')->nullable()->after('owner_explanation');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->dropColumn(['event_record_type', 'parent_source_opportunity_id', 'owner_action_v2']);
        });
    }
};
