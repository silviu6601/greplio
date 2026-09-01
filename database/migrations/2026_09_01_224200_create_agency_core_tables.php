<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('active');
            $table->string('logo_path')->nullable();
            $table->string('report_header')->nullable();
            $table->string('report_footer')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('accent_color')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['owner_user_id', 'status']);
            $table->index(['status', 'slug']);
        });

        Schema::create('agency_tenants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('accepted');
            $table->string('relationship_type')->default('managed_client');
            $table->string('display_name_override')->nullable();
            $table->timestamp('managed_since')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['agency_id', 'tenant_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['agency_id', 'status']);
        });

        Schema::create('agency_user_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('agency_manager');
            $table->boolean('all_clients')->default(true);
            $table->timestamps();

            $table->unique(['agency_id', 'user_id']);
            $table->index(['agency_id', 'role']);
            $table->index(['user_id', 'agency_id']);
        });

        Schema::create('agency_user_tenant_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['agency_id', 'user_id', 'tenant_id']);
            $table->index(['user_id', 'agency_id']);
            $table->index(['tenant_id']);
        });

        Schema::create('agency_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['agency_id', 'created_at']);
            $table->index(['agency_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_audit_events');
        Schema::dropIfExists('agency_user_tenant_scopes');
        Schema::dropIfExists('agency_user_assignments');
        Schema::dropIfExists('agency_tenants');
        Schema::dropIfExists('agency_accounts');
    }
};
