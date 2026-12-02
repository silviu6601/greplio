<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_searches', function (Blueprint $table) {
            $table->string('anonymous_session_hash', 64)->nullable()->after('maps_url')->index();
        });

        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->string('anonymous_session_hash', 64)->nullable()->after('listing_key')->index();
            $table->text('public_token_encrypted')->nullable()->after('public_token_hash');
            $table->string('identity_verification', 64)->nullable()->after('category');
        });

        Schema::create('prospect_provider_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prospect_search_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('prospect_report_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('operation');
            $table->string('idempotency_key', 64)->unique();
            $table->string('status')->default('running');
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->json('result')->nullable();
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->string('cost_basis')->default('unknown');
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['prospect_report_id', 'operation', 'status'], 'prospect_calls_report_operation_status');
        });

        Schema::create('prospect_rights_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->string('environment');
            $table->timestamp('reviewed_at');
            $table->json('reviewed_sources');
            $table->json('covered_uses');
            $table->json('exclusions')->nullable();
            $table->text('retention_notes');
            $table->text('unresolved_questions')->nullable();
            $table->string('decision');
            $table->timestamps();
        });

        Schema::create('prospect_admin_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('environment');
            $table->string('event');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['environment', 'event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_admin_audits');
        Schema::dropIfExists('prospect_rights_reviews');
        Schema::dropIfExists('prospect_provider_calls');

        Schema::table('prospect_reports', function (Blueprint $table) {
            $table->dropIndex(['anonymous_session_hash']);
            $table->dropColumn(['anonymous_session_hash', 'public_token_encrypted', 'identity_verification']);
        });

        Schema::table('prospect_searches', function (Blueprint $table) {
            $table->dropIndex(['anonymous_session_hash']);
            $table->dropColumn('anonymous_session_hash');
        });
    }
};
