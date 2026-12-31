<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->string('search_language', 8)->nullable()->after('google_connected_at');
            $table->json('secondary_search_languages')->nullable()->after('search_language');
        });
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn(['search_language', 'secondary_search_languages']);
        });
    }
};
