<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->string('opportunity_kind')->nullable()->after('source_type')
                ->comment('specific_event, event_directory, seasonal_prompt, attraction_or_things_to_do, ticketing_search_page, social_page, unknown');
            $table->string('actionability')->nullable()->after('opportunity_kind')
                ->comment('ready_to_generate, needs_verification, source_page_only, outdated, weak');
            $table->json('quality_flags')->nullable()->after('actionability');
            $table->unsignedTinyInteger('quality_score')->default(0)->after('quality_flags');
            $table->unsignedTinyInteger('actionability_score')->default(0)->after('quality_score');
            $table->boolean('verification_required')->default(false)->after('actionability_score');

            $table->index(['actionability']);
            $table->index(['verification_required']);
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->dropIndex(['actionability']);
            $table->dropIndex(['verification_required']);
            $table->dropColumn([
                'opportunity_kind',
                'actionability',
                'quality_flags',
                'quality_score',
                'actionability_score',
                'verification_required',
            ]);
        });
    }
};
