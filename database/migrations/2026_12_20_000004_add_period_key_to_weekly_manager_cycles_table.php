<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_manager_cycles', function (Blueprint $table): void {
            $table->string('period_key', 32)->nullable()->after('trigger');
        });

        DB::table('weekly_manager_cycles')->whereNull('period_key')->orderBy('id')->chunkById(100, function ($cycles): void {
            foreach ($cycles as $cycle) {
                $stamp = $cycle->started_at ?? $cycle->created_at;
                $time = is_string($stamp) ? strtotime($stamp) : false;

                if ($time === false) {
                    $time = time();
                }

                DB::table('weekly_manager_cycles')->where('id', $cycle->id)->update([
                    'period_key' => date('o-W', $time),
                ]);
            }
        });

        Schema::table('weekly_manager_cycles', function (Blueprint $table): void {
            $table->unique(['location_id', 'period_key', 'trigger'], 'weekly_manager_cycles_period_unique');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_manager_cycles', function (Blueprint $table): void {
            $table->dropUnique('weekly_manager_cycles_period_unique');
            $table->dropColumn('period_key');
        });
    }
};
