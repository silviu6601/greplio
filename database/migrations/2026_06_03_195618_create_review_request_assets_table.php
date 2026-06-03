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
        Schema::create('review_request_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('asset_type');
            $table->string('status')->default('active');
            $table->boolean('is_default')->default(false);
            $table->text('review_link');
            $table->text('custom_message');
            $table->string('qr_format')->default('svg');
            $table->longText('qr_payload')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('asset_type');
            $table->index('status');
            $table->index('is_default');
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'asset_type']);
            $table->index(['tenant_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_request_assets');
    }
};
