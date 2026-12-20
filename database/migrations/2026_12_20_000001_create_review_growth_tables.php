<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_growth_materials', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('material_type', 32);
            $table->string('title');
            $table->text('review_url');
            $table->string('scan_url');
            $table->string('qr_path')->nullable();
            $table->string('png_path')->nullable();
            $table->string('pdf_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id']);
        });

        Schema::create('review_material_scans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('material_id')->constrained('review_growth_materials')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_key', 64);
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('scanned_at');
            $table->timestamps();

            $table->index(['material_id', 'visitor_key']);
        });

        Schema::create('review_growth_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->nullable()->constrained('review_growth_materials')->nullOnDelete();
            $table->string('title');
            $table->string('status', 24)->default('pending');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('snooze_until')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['location_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_growth_reminders');
        Schema::dropIfExists('review_material_scans');
        Schema::dropIfExists('review_growth_materials');
    }
};
