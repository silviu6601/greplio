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
        Schema::create('ai_cost_reservations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->string('operation');
            $table->string('provider');
            $table->string('model');
            $table->string('status')->default('reserved');
            $table->string('pricing_status');
            $table->decimal('reserved_cost_usd', 12, 6);
            $table->decimal('estimated_cost_usd', 12, 6)->nullable();
            $table->decimal('provider_confirmed_cost_usd', 12, 6)->nullable();
            $table->string('cost_basis');
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->string('error_category')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['ai_brain_feature_id', 'status', 'expires_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::table('ai_research_runs', function (Blueprint $table) {
            $table->foreignId('ai_cost_reservation_id')->nullable()->after('ai_brain_prompt_id')->constrained('ai_cost_reservations')->nullOnDelete();
            $table->string('cost_basis')->default('estimated')->after('actual_cost');
            $table->unsignedInteger('attempt')->default(1)->after('cost_basis');
            $table->timestamp('cost_confirmed_at')->nullable()->after('attempt');
        });

        Schema::table('ai_evaluations', function (Blueprint $table) {
            $table->foreignId('ai_cost_reservation_id')->nullable()->after('ai_brain_prompt_id')->constrained('ai_cost_reservations')->nullOnDelete();
            $table->string('evaluation_spec')->default('review_replies')->after('ai_knowledge_version_id');
            $table->string('cost_basis')->default('estimated')->after('actual_cost');
            $table->unsignedInteger('attempt')->default(1)->after('cost_basis');
            $table->timestamp('cost_confirmed_at')->nullable()->after('attempt');
        });

        Schema::table('ai_executions', function (Blueprint $table) {
            $table->foreignId('ai_cost_reservation_id')->nullable()->after('ai_knowledge_version_id')->constrained('ai_cost_reservations')->nullOnDelete();
            $table->string('cost_basis')->default('estimated')->after('actual_cost');
            $table->decimal('provider_confirmed_cost_usd', 12, 6)->nullable()->after('cost_basis');
            $table->unsignedInteger('attempt')->default(1)->after('provider_confirmed_cost_usd');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_executions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_cost_reservation_id');
            $table->dropColumn(['cost_basis', 'provider_confirmed_cost_usd', 'attempt']);
        });

        Schema::table('ai_evaluations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_cost_reservation_id');
            $table->dropColumn(['evaluation_spec', 'cost_basis', 'attempt', 'cost_confirmed_at']);
        });

        Schema::table('ai_research_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_cost_reservation_id');
            $table->dropColumn(['cost_basis', 'attempt', 'cost_confirmed_at']);
        });

        Schema::dropIfExists('ai_cost_reservations');
    }
};
