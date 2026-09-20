<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 31B.1 — measures taken against the wrong geography are kept as
     * audit history but excluded from the canonical dataset.
     */
    public function up(): void
    {
        Schema::table('location_visibility_snapshots', function (Blueprint $table): void {
            $table->timestamp('invalidated_at')->nullable()->index()->after('status');
            $table->string('invalidated_reason')->nullable()->after('invalidated_at');
        });
    }

    public function down(): void
    {
        Schema::table('location_visibility_snapshots', function (Blueprint $table): void {
            $table->dropColumn(['invalidated_at', 'invalidated_reason']);
        });
    }
};
