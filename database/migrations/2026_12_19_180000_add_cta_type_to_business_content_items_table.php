<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_content_items', function (Blueprint $table) {
            $table->string('cta_type', 40)->nullable()->after('call_to_action');
        });
    }

    public function down(): void
    {
        Schema::table('business_content_items', function (Blueprint $table) {
            $table->dropColumn('cta_type');
        });
    }
};
