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
        Schema::create('location_user_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('assignment_role')->nullable();
            $table->boolean('receives_alerts')->default(true);
            $table->boolean('receives_tasks')->default(true);
            $table->boolean('receives_reports')->default(false);
            $table->boolean('is_primary')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'user_id'], 'location_user_assignment_unique');
            $table->index(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'location_id']);
        });

        Schema::create('location_team_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('assignment_role')->nullable();
            $table->boolean('receives_alerts')->default(true);
            $table->boolean('receives_tasks')->default(true);
            $table->boolean('receives_reports')->default(false);
            $table->boolean('is_primary')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'team_id'], 'location_team_assignment_unique');
            $table->index(['tenant_id', 'team_id']);
            $table->index(['tenant_id', 'location_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_team_assignments');
        Schema::dropIfExists('location_user_assignments');
    }
};
