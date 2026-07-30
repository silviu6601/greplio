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
        Schema::table('review_request_assets', function (Blueprint $table) {
            $table->uuid('public_key')->nullable()->unique()->after('id');
            $table->unsignedInteger('scan_count')->default(0)->after('qr_payload');
            $table->timestamp('last_scanned_at')->nullable()->after('scan_count');
            $table->index(['tenant_id', 'status', 'public_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_assets', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'public_key']);
            $table->dropColumn(['public_key', 'scan_count', 'last_scanned_at']);
        });
    }
};
