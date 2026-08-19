<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $allStars = json_encode([1, 2, 3, 4, 5]);

        DB::table('location_monitoring_settings')
            ->select(['id', 'auto_safe_only_ratings'])
            ->whereNull('auto_safe_only_ratings')
            ->orWhere('auto_safe_only_ratings', json_encode([5]))
            ->orderBy('id')
            ->chunkById(500, function ($settings) use ($allStars): void {
                foreach ($settings as $setting) {
                    $current = $setting->auto_safe_only_ratings;
                    $decoded = is_string($current) ? json_decode($current, true) : $current;

                    if ($decoded === null || $decoded === [5]) {
                        DB::table('location_monitoring_settings')
                            ->where('id', $setting->id)
                            ->update(['auto_safe_only_ratings' => $allStars]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('location_monitoring_settings')
            ->where('auto_safe_only_ratings', json_encode([1, 2, 3, 4, 5]))
            ->update(['auto_safe_only_ratings' => json_encode([5])]);
    }
};
