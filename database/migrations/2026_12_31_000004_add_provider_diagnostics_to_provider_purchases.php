<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_purchases', function (Blueprint $table) {
            // The provider's own numeric status code and message, kept for every failure or
            // ambiguity so an outage, invalid field, rate limit and missing task can be told apart.
            $table->unsignedInteger('provider_status_code')->nullable()->after('error');
            $table->string('provider_status_message', 300)->nullable()->after('provider_status_code');
        });
    }

    public function down(): void
    {
        Schema::table('provider_purchases', function (Blueprint $table) {
            $table->dropColumn(['provider_status_code', 'provider_status_message']);
        });
    }
};
