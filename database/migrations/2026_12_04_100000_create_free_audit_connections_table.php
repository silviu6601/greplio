<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('free_audit_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('team_id');
            $table->string('state_hash', 64)->unique();
            $table->string('status', 24)->default('pending');
            $table->string('selected_channel_id')->nullable();
            $table->string('selected_channel_name')->nullable();
            $table->string('selected_channel_address')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropForeign(['prospect_search_id']);
            $table->unsignedBigInteger('prospect_search_id')->nullable()->change();
            $table->foreign('prospect_search_id')->references('id')->on('prospect_searches')->cascadeOnDelete();

            $table->string('audit_mode', 20)->default('public')->after('identity_verification');
            $table->foreignId('connection_id')->nullable()->after('audit_mode')->constrained('free_audit_connections')->nullOnDelete();
            $table->json('profile_snapshot')->nullable()->after('business_snapshot');
            $table->json('source_comparison')->nullable()->after('profile_snapshot');
            $table->json('business_data')->nullable()->after('source_comparison');
            $table->json('google_search_keywords')->nullable()->after('search_visibility');
        });
    }

    public function down(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropColumn(['audit_mode', 'connection_id', 'profile_snapshot', 'source_comparison', 'business_data', 'google_search_keywords']);
        });

        Schema::dropIfExists('free_audit_connections');
    }
};
