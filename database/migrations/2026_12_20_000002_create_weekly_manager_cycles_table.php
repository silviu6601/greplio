<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_manager_cycles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24)->default('completed');
            $table->string('trigger', 24)->default('manual');
            $table->json('summary');
            $table->json('activity');
            $table->timestamp('started_at');
            $table->timestamp('finished_at');
            $table->timestamps();

            $table->index(['location_id', 'finished_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_manager_cycles');
    }
};
