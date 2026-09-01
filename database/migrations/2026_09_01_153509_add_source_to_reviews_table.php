<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->string('source')->nullable()->after('provider_slug');
        });

        // Backfill: the DataForSEO adapter serves Google reviews.
        DB::table('reviews')->where('provider_slug', 'dataforseo')->whereNull('source')->update(['source' => 'google']);
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
