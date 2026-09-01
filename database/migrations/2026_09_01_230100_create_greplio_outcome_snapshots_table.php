<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('greplio_outcome_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('signal_type', 40);
            $table->string('signal_key', 80)->default('all');
            $table->string('period_type', 10)->default('week');
            $table->date('period_start');
            $table->date('period_end');
            $table->json('value')->nullable();
            $table->string('source_fingerprint')->nullable();
            $table->timestamp('observed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'signal_type', 'signal_key', 'period_type', 'period_start'], 'outcome_snapshot_unique');
            $table->index(['tenant_id', 'period_type', 'period_start'], 'outcome_snap_period_idx');
            $table->index(['tenant_id', 'signal_type'], 'outcome_snap_signal_idx');
            $table->index(['tenant_id', 'location_id', 'signal_type'], 'outcome_snap_loc_signal_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('greplio_outcome_snapshots');
    }
};
