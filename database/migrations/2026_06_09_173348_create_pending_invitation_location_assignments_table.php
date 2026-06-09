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
        Schema::create('pending_invitation_location_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invitation_id')->constrained('invitations')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('assignment_role')->nullable();
            $table->boolean('receives_alerts')->default(true);
            $table->boolean('receives_tasks')->default(true);
            $table->boolean('receives_reports')->default(false);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'invitation_id', 'location_id'], 'pending_invitation_location_unique');
            $table->unique(['tenant_id', 'invitation_id', 'team_id'], 'pending_invitation_team_unique');
            $table->index(['tenant_id', 'invitation_id'], 'pending_invitation_tenant_invitation_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_invitation_location_assignments');
    }
};
