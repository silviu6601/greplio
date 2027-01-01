<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_content_generations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_content_item_id')->nullable()->constrained('business_content_items')->nullOnDelete();
            $table->string('period_key', 8);
            $table->date('week_start_date');
            $table->date('week_end_date');
            $table->string('timezone', 64);
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(1);
            $table->json('topic_snapshot')->nullable();
            $table->json('evidence_snapshot')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'period_key']);
            $table->index(['tenant_id', 'location_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_content_generations');
    }
};
