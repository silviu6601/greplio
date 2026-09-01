<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('management_templates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('scope')->default('agency');
            $table->foreignId('agency_id')->nullable()->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('template_type');
            $table->unsignedInteger('version')->default(1);
            $table->json('settings')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['agency_id', 'template_type', 'is_active']);
            $table->index(['tenant_id', 'template_type']);
        });

        Schema::create('management_template_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('management_templates')->cascadeOnDelete();
            $table->foreignId('agency_id')->nullable()->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('scope_key')->default('tenant');
            $table->foreignId('location_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status')->default('applied');
            $table->json('settings_snapshot')->nullable();
            $table->boolean('external_autonomy_confirmed')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['template_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('agency_client_summaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained('agency_accounts')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('priority')->default('management_active');
            $table->unsignedTinyInteger('priority_rank')->default(99);
            $table->json('summary')->nullable();
            $table->timestamp('generated_at')->useCurrent();
            $table->timestamps();

            $table->unique(['agency_id', 'tenant_id']);
            $table->index(['agency_id', 'priority_rank']);
            $table->index(['tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_client_summaries');
        Schema::dropIfExists('management_template_applications');
        Schema::dropIfExists('management_templates');
    }
};
