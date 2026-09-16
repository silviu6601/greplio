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
        Schema::create('customer_recovery_playbooks', function (Blueprint $table) {
            $table->id();

            /*
             * Versioned Customer Recovery & Review Policy Playbook. The runtime
             * engine receives only the structured, extracted guidance stored
             * here — never raw web content.
             */
            $table->string('version')->unique();
            $table->string('status')->default('active')->index();
            $table->timestamp('refreshed_at')->nullable();
            $table->json('guidance');
            $table->json('sources')->nullable();
            $table->string('source_digest')->nullable();
            $table->string('research_provider')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_recovery_playbooks');
    }
};
