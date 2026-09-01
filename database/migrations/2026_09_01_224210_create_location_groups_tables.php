<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_groups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('region');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'type', 'name']);
            $table->index(['tenant_id', 'type']);
        });

        Schema::create('location_group_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('location_groups')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['group_id', 'location_id']);
            $table->index(['location_id']);
            $table->index(['tenant_id', 'group_id']);
        });

        Schema::create('location_group_user_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('location_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('assignment_role')->default('regional_manager');
            $table->timestamps();

            $table->unique(['group_id', 'user_id']);
            $table->index(['user_id', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_group_user_assignments');
        Schema::dropIfExists('location_group_locations');
        Schema::dropIfExists('location_groups');
    }
};
