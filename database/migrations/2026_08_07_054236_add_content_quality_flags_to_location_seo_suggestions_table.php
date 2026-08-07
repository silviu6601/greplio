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
        Schema::table('location_seo_suggestions', function (Blueprint $table) {
            $table->json('content_quality_flags')->nullable()->after('metadata')
                ->comment('Quality flags from source event opportunity classifier: generated_from_weak_event_opportunity, etc.');
        });
    }

    public function down(): void
    {
        Schema::table('location_seo_suggestions', function (Blueprint $table) {
            $table->dropColumn('content_quality_flags');
        });
    }
};
