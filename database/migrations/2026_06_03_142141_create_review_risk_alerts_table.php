<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('review_risk_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->string('category')->index();
            $table->string('alert_key');
            $table->string('matched_keyword')->nullable();
            $table->string('severity')->index();
            $table->unsignedTinyInteger('risk_score')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('review_id');
            $table->index(['tenant_id', 'location_id']);
            $table->unique(['tenant_id', 'review_id', 'alert_key'], 'review_risk_alerts_unique_per_review');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_risk_alerts');
    }
};
