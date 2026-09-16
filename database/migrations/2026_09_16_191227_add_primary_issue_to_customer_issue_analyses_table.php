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
        Schema::table('customer_issue_analyses', function (Blueprint $table) {
            /*
             * Customer-facing short label chosen by the engine ("Long wait for
             * food"). Stored next to the taxonomy code so the shadow artifact
             * can be reviewed without re-running the model.
             */
            $table->string('primary_issue')->nullable()->after('priority');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_issue_analyses', function (Blueprint $table) {
            $table->dropColumn('primary_issue');
        });
    }
};
