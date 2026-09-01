<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->string('source_location_id')->nullable()->after('provider_slug');
            $table->timestamp('first_seen_at')->nullable()->after('source_synced_at');
            $table->timestamp('last_seen_at')->nullable()->after('first_seen_at');
            $table->timestamp('source_removed_at')->nullable()->after('last_seen_at');
            $table->index(['tenant_id', 'provider_slug', 'external_review_id'], 'rv_tenant_source_external');
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('rv_tenant_source_external');
            $table->dropColumn(['source_location_id', 'first_seen_at', 'last_seen_at', 'source_removed_at']);
        });
    }
};
