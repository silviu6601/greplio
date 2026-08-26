<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deterministic fail-closed repair: for every exact Google profile /
        // channel that currently has MORE THAN ONE active verified PRIMARY
        // binding, demote ALL of those bindings to needs_review with a
        // conflict marker. No arbitrary winner is chosen; a human must
        // explicitly re-bind the intended location. Rows are preserved
        // (audit/history), only the publishable status changes.
        $duplicates = DB::table('location_social_destinations')
            ->select('provider', 'provider_channel_id')
            ->where('provider', 'GOOGLE_BUSINESS')
            ->where('role', 'primary')
            ->where('status', 'verified')
            ->whereNotNull('verified_at')
            ->groupBy('provider', 'provider_channel_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            DB::table('location_social_destinations')
                ->where('provider', $duplicate->provider)
                ->where('provider_channel_id', $duplicate->provider_channel_id)
                ->where('role', 'primary')
                ->where('status', 'verified')
                ->whereNotNull('verified_at')
                ->update([
                    'status' => 'needs_review',
                    'verified_at' => null,
                    'metadata' => DB::raw(
                        "JSON_SET(COALESCE(metadata, JSON_OBJECT()), '$.binding_conflict', "
                        ."JSON_OBJECT('reason', 'duplicate_verified_bindings', 'marked_at', NOW()))",
                    ),
                ]);
        }

        Schema::table('location_social_destinations', function (Blueprint $table): void {
            // Generated key: only an active verified PRIMARY publishing binding
            // participates in uniqueness. Historical/inactive rows keep NULL and
            // never collide.
            $table->string('verified_binding_key')
                ->nullable()
                ->storedAs("IF(status = 'verified' AND role = 'primary', CONCAT(provider, ':', provider_channel_id), NULL)")
                ->after('metadata');

            $table->unique('verified_binding_key', 'lsd_verified_binding_key_unique');
            $table->index(['provider', 'provider_channel_id'], 'lsd_provider_channel_index');
        });
    }

    public function down(): void
    {
        Schema::table('location_social_destinations', function (Blueprint $table): void {
            $table->dropUnique('lsd_verified_binding_key_unique');
            $table->dropIndex('lsd_provider_channel_index');
            $table->dropColumn('verified_binding_key');
        });
    }
};
