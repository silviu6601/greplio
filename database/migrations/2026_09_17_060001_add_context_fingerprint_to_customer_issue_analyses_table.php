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
             * Step 26B — a stable fingerprint of everything that can change the
             * classification (review content, prompt version, playbook version).
             * The queued analysis job compares it with the stored row and skips
             * the provider call when nothing material changed, so re-syncing the
             * same reviews never pays for the same answer twice.
             */
            $table->string('context_fingerprint', 64)->nullable()->after('prompt_version');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_issue_analyses', function (Blueprint $table) {
            $table->dropColumn('context_fingerprint');
        });
    }
};
