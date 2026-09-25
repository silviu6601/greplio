<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 40A.2C — keep the raw AI draft so gate tuning and re-validation are
     * deterministic and never require another paid generation.
     */
    public function up(): void
    {
        Schema::table('review_trainings', function (Blueprint $table) {
            $table->json('draft_content')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('review_trainings', function (Blueprint $table) {
            $table->dropColumn('draft_content');
        });
    }
};
