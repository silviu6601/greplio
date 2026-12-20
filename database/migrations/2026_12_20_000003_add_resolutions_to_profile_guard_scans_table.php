<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profile_guard_scans', function (Blueprint $table): void {
            $table->json('resolutions')->nullable()->after('findings');
        });
    }

    public function down(): void
    {
        Schema::table('profile_guard_scans', function (Blueprint $table): void {
            $table->dropColumn('resolutions');
        });
    }
};
