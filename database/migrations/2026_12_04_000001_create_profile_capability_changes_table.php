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
        Schema::create('profile_capability_changes', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->default('google_business_profile');
            $table->string('category_key')->nullable();
            $table->string('region_code', 12)->nullable();
            $table->string('language_code', 12)->nullable();
            $table->string('capability_key');
            $table->string('change_type', 32);
            $table->json('old_definition')->nullable();
            $table->json('new_definition')->nullable();
            $table->string('source_url')->nullable();
            $table->string('status', 32)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->string('change_hash', 64)->unique();
            $table->timestamps();

            $table->index(['provider', 'capability_key', 'status'], 'profile_capability_change_lookup');
            $table->index(['change_type', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profile_capability_changes');
    }
};
