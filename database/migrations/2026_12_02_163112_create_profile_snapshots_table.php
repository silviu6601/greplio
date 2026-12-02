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
        Schema::create('profile_snapshots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('status')->default('completed');
            $table->string('identity_match_status')->default('verified');
            $table->json('normalized');
            $table->json('capability_matrix')->nullable();
            $table->json('provider_metadata')->nullable();
            $table->string('content_hash', 64);
            $table->timestamp('captured_at');
            $table->timestamp('expires_at');
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->string('cost_basis')->default('no_charge');
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'provider', 'captured_at']);
            $table->index(['provider', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profile_snapshots');
    }
};
