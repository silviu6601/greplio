<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 33A — shadow-only executive report intelligence.
 *
 * One row per (tenant, period, scope) fingerprint. It never drives the
 * production report UI, delivery or scheduling; it exists so the vNext
 * executive contract can be audited with zero AI calls on unchanged facts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('report_executive_summaries')) {
            return;
        }

        Schema::create('report_executive_summaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('period_key');
            $table->string('period_type');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('scope_key');
            $table->json('location_ids')->nullable();
            $table->string('prompt_version');
            $table->string('playbook_version');
            $table->string('truth_fingerprint', 64);
            $table->string('status')->default('pending');
            $table->text('summary')->nullable();
            $table->json('payload')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->float('latency_ms')->nullable();
            $table->string('request_id')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'period_key', 'scope_key']);
            $table->index(['tenant_id', 'period_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_executive_summaries');
    }
};
