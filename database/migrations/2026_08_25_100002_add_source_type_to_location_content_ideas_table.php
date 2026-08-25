<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_content_ideas', function (Blueprint $table): void {
            $table->string('source_type')->default('content_idea')->index()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('location_content_ideas', function (Blueprint $table): void {
            $table->dropColumn('source_type');
        });
    }
};
