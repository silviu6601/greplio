<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 35B — prepared Profile Health suggestions.
 *
 * Greplio may PREPARE business-information wording (never publish it). The row
 * keeps the grounding facts, the model provenance and the context fingerprint
 * so stale wording can never be shown after the profile facts changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_profile_health_preparations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('artifact_type')->default('business_information');
            $table->json('payload')->nullable();
            $table->json('source_facts')->nullable();
            $table->string('context_fingerprint', 64)->nullable();
            $table->string('prompt_version')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'artifact_type'], 'profile_health_preparations_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_profile_health_preparations');
    }
};
