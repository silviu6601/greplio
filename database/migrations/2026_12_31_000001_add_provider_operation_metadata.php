<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_purchases', function (Blueprint $table) {
            // Explicit market attribution, independent of the request payload echo.
            $table->string('country_code', 8)->nullable()->after('environment');
            $table->string('language_code', 8)->nullable()->after('country_code');
            // How long the provider took, and how many records the answer held.
            $table->unsignedInteger('duration_ms')->nullable()->after('task_id');
            $table->unsignedInteger('returned_records')->nullable()->after('duration_ms');
        });
    }

    public function down(): void
    {
        Schema::table('provider_purchases', function (Blueprint $table) {
            $table->dropColumn(['country_code', 'language_code', 'duration_ms', 'returned_records']);
        });
    }
};
