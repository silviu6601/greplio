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
        Schema::create('reputation_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('task_type');
            $table->string('status')->default('open');
            $table->string('title');
            $table->text('description')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('proof_upload_path')->nullable();
            $table->string('recurrence')->nullable();
            $table->string('source')->nullable();
            $table->string('source_key')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('assigned_to_user_id');
            $table->index('task_type');
            $table->index('status');
            $table->index('due_at');
            $table->index('source');
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'task_type']);
            $table->unique(['tenant_id', 'location_id', 'source_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reputation_tasks');
    }
};
