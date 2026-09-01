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
        Schema::create('customer_data_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('source_type');
            $table->json('external_location_mapping')->nullable();
            $table->string('token_hash')->unique();
            $table->string('token_preview')->nullable();
            $table->string('status')->default('active')->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('last_ingestion_at')->nullable();
            $table->unsignedBigInteger('events_received')->default(0);
            $table->unsignedBigInteger('events_accepted')->default(0);
            $table->unsignedBigInteger('events_duplicate')->default(0);
            $table->unsignedBigInteger('events_invalid')->default(0);
            $table->unsignedBigInteger('events_unresolved')->default(0);
            $table->unsignedBigInteger('recipients_created')->default(0);
            $table->unsignedBigInteger('recipients_updated')->default(0);
            $table->unsignedBigInteger('last_errors')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'last_ingestion_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_data_connections');
    }
};
