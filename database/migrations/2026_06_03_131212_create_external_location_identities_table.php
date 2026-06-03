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
        Schema::create('external_location_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('location_id')->constrained()->onDelete('cascade');
            $table->string('provider_slug');
            $table->string('provider_location_id')->nullable();
            $table->string('external_id_type')->nullable();
            $table->string('external_id_value')->nullable();
            $table->string('place_id')->nullable();
            $table->string('cid')->nullable();
            $table->string('feature_id')->nullable();
            $table->text('maps_url')->nullable();
            $table->text('profile_url')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index(['provider_slug', 'provider_location_id'], 'eli_provider_location_idx');
            $table->index(['tenant_id', 'provider_slug'], 'eli_tenant_provider_idx');
            $table->unique(['tenant_id', 'location_id', 'provider_slug', 'provider_location_id'], 'eli_unique_provider_location');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('external_location_identities');
    }
};
