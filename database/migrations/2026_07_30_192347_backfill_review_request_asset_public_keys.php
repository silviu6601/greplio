<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('review_request_assets')
            ->whereNull('public_key')
            ->orderBy('id')
            ->each(function (object $row): void {
                DB::table('review_request_assets')
                    ->where('id', $row->id)
                    ->update([
                        'public_key' => (string) Str::uuid(),
                    ]);
            });

        DB::table('review_request_assets')
            ->whereNotNull('public_key')
            ->whereNotNull('review_link')
            ->where('review_link', '!=', '')
            ->orderBy('id')
            ->each(function (object $row): void {
                $payload = json_decode((string) ($row->qr_payload ?? '{}'), true) ?: [];

                if (empty($payload['scan_url'])) {
                    $scanUrl = url('/r/'.$row->public_key);
                    $payload['target_type'] = 'tracked_redirect';
                    $payload['scan_url'] = $scanUrl;
                    $payload['generated_at'] = $payload['generated_at'] ?? now()->toIso8601String();

                    DB::table('review_request_assets')
                        ->where('id', $row->id)
                        ->update([
                            'qr_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                        ]);
                }
            });
    }

    public function down(): void
    {
        // No destructive rollback for backfill data.
    }
};
