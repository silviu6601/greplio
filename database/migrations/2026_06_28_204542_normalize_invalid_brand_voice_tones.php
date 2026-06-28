<?php

use App\Constants\BrandVoiceTone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('brand_voice_settings')
            ->select(['id', 'tone'])
            ->orderBy('id')
            ->chunkById(100, function ($settings): void {
                foreach ($settings as $setting) {
                    $normalizedTone = BrandVoiceTone::normalize($setting->tone);

                    if ($normalizedTone === $setting->tone) {
                        continue;
                    }

                    DB::table('brand_voice_settings')
                        ->where('id', $setting->id)
                        ->update([
                            'tone' => $normalizedTone,
                            'updated_at' => now(),
                        ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Irreversible: the original invalid legacy text cannot be reconstructed safely.
    }
};
