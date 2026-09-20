<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 31A — shadow Local Visibility intelligence.
     *
     * One row per tenant+location: the newest parsed vNext result plus the
     * fingerprint that produced it. The production page does not read this
     * table yet; it exists so the strategy can be inspected safely and so an
     * unchanged measurement set never pays for the same analysis twice.
     */
    public function up(): void
    {
        Schema::create('local_visibility_intelligence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('prompt_version');
            $table->string('context_fingerprint', 64)->index();
            $table->string('status')->default('ok')->index();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->json('payload')->nullable();
            $table->json('raw')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id'], 'lvi_tenant_location_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_visibility_intelligence');
    }
};
