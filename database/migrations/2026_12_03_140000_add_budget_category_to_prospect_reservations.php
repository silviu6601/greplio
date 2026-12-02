<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('prospect_budget_reservations', 'category')) {
            Schema::table('prospect_budget_reservations', function (Blueprint $table): void {
                $table->string('category')->default('provider')->after('actual_usd');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('prospect_budget_reservations', 'category')) {
            Schema::table('prospect_budget_reservations', function (Blueprint $table): void {
                $table->dropColumn('category');
            });
        }
    }
};
