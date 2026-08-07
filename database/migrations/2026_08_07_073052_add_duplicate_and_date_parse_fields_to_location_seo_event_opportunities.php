<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            // Duplicate grouping
            $table->string('duplicate_group_key')->nullable()->after('actionability_score');
            $table->unsignedInteger('duplicate_rank')->default(1)->after('duplicate_group_key');
            $table->boolean('is_duplicate_canonical')->default(true)->after('duplicate_rank');
            $table->unsignedInteger('duplicate_count')->default(1)->after('is_duplicate_canonical');
            $table->boolean('duplicate_hidden_from_default_queue')->default(false)->after('duplicate_count');

            // Date parsing
            $table->string('date_text_raw')->nullable()->after('duplicate_hidden_from_default_queue');
            $table->unsignedTinyInteger('date_parse_confidence')->default(0)->after('date_text_raw');
            $table->date('parsed_event_start_date')->nullable()->after('date_parse_confidence');
            $table->date('parsed_event_end_date')->nullable()->after('parsed_event_start_date');

            // Default queue visibility
            $table->boolean('default_queue_visible')->default(true)->after('parsed_event_end_date');
            $table->string('default_queue_hidden_reason')->nullable()->after('default_queue_visible');

            $table->index(['duplicate_group_key']);
            $table->index(['is_duplicate_canonical']);
            $table->index(['default_queue_visible']);
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_event_opportunities', function (Blueprint $table): void {
            $table->dropIndex(['duplicate_group_key']);
            $table->dropIndex(['is_duplicate_canonical']);
            $table->dropIndex(['default_queue_visible']);
            $table->dropColumn([
                'duplicate_group_key',
                'duplicate_rank',
                'is_duplicate_canonical',
                'duplicate_count',
                'duplicate_hidden_from_default_queue',
                'date_text_raw',
                'date_parse_confidence',
                'parsed_event_start_date',
                'parsed_event_end_date',
                'default_queue_visible',
                'default_queue_hidden_reason',
            ]);
        });
    }
};
