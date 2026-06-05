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
        Schema::create('provider_raw_payloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_slug');
            $table->string('payload_type');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('external_task_id')->nullable();
            $table->string('external_object_id')->nullable();
            $table->string('payload_hash');
            $table->json('payload_json');
            $table->unsignedInteger('payload_schema_version')->default(1);
            $table->timestamp('received_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id']);
            $table->index(['provider_slug', 'payload_type']);
            $table->index('external_task_id');
            $table->index('external_object_id');
            $table->index('payload_hash');
            $table->index('expires_at');
            $table->index(['source_type', 'source_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_raw_payloads');
    }
};
