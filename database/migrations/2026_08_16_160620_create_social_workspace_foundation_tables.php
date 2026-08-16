<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_workspaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('provider_slug')->default('bundle_social');
            $table->string('external_team_id')->nullable();
            $table->string('role')->default('primary');
            $table->string('status')->default('not_connected');
            $table->string('name')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'provider_slug', 'external_team_id'], 'sw_location_provider_team_unique');
            $table->index(['tenant_id', 'status'], 'sw_tenant_status_index');
            $table->index(['location_id', 'provider_slug', 'role'], 'sw_location_provider_role_index');
        });

        Schema::create('social_provider_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('provider_user_id')->nullable();
            $table->string('external_id')->nullable();
            $table->string('display_name')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('last_seen_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'provider', 'provider_user_id'], 'spi_provider_user_unique');
            $table->index(['tenant_id', 'provider'], 'spi_tenant_provider_index');
        });

        Schema::create('social_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_identity_id')->nullable();
            $table->string('provider');
            $table->string('external_social_account_id')->nullable();
            $table->string('selected_channel_id')->nullable();
            $table->string('status')->default('not_connected');
            $table->timestamp('last_reconciled_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['social_workspace_id', 'provider'], 'sc_workspace_provider_unique');
            $table->index(['tenant_id', 'provider'], 'sc_tenant_provider_index');
            $table->index('external_social_account_id', 'sc_external_account_index');
            $table->foreign('provider_identity_id')
                ->references('id')
                ->on('social_provider_identities')
                ->nullOnDelete();
        });

        Schema::create('social_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('external_channel_id');
            $table->string('external_destination_id')->nullable();
            $table->string('name')->nullable();
            $table->string('address')->nullable();
            $table->string('avatar_url')->nullable();
            $table->string('destination_identity_hash')->nullable();
            $table->string('status')->default('discovered');
            $table->timestamp('last_seen_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['social_connection_id', 'external_channel_id'], 'sd_connection_channel_unique');
            $table->index(['tenant_id', 'provider'], 'sd_tenant_provider_index');
            $table->index('destination_identity_hash', 'sd_identity_hash_index');
        });

        Schema::create('location_social_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_destination_id')->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('provider_channel_id');
            $table->string('role')->default('primary');
            $table->string('status')->default('candidate');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'provider', 'role'], 'lsd_location_provider_role_unique');
            $table->unique(['social_connection_id', 'provider_channel_id'], 'lsd_connection_channel_unique');
            $table->index(['tenant_id', 'provider', 'status'], 'lsd_tenant_provider_status_index');
        });

        Schema::create('social_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key')->unique();
            $table->string('event_type');
            $table->string('provider_team_id')->nullable();
            $table->string('provider_object_id')->nullable();
            $table->json('payload');
            $table->string('status')->default('received');
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['provider_team_id', 'event_type'], 'swe_team_event_index');
            $table->index('status', 'swe_status_index');
        });

        Schema::create('social_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->nullableMorphs('actor');
            $table->string('event');
            $table->nullableMorphs('target');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'sae_tenant_created_index');
            $table->index(['target_type', 'target_id'], 'sae_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_audit_events');
        Schema::dropIfExists('social_webhook_events');
        Schema::dropIfExists('location_social_destinations');
        Schema::dropIfExists('social_destinations');
        Schema::dropIfExists('social_connections');
        Schema::dropIfExists('social_provider_identities');
        Schema::dropIfExists('social_workspaces');
    }
};
