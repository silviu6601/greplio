<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->json('recipient_user_ids')->nullable();
            $table->json('weekdays');
            $table->string('remind_at', 5);
            $table->string('timezone');
            $table->boolean('use_working_hours')->default(true);
            $table->boolean('enabled')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id'], 'review_reminders_tenant_location_unique');
        });

        Schema::create('review_reminder_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_reminder_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('scheduled_for');
            $table->string('occurrence_key');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->string('skipped_reason')->nullable();
            $table->json('channel_summary')->nullable();
            $table->string('notification_dedupe_key')->nullable();
            $table->timestamps();

            $table->unique('occurrence_key', 'review_reminder_occurrences_key_unique');
            $table->index(['tenant_id', 'scheduled_for'], 'review_reminder_occurrences_tenant_due');
        });

        Schema::create('review_trainings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('training_version');
            $table->string('source_fingerprint');
            $table->string('language', 12);
            $table->json('content');
            $table->string('compliance_status');
            $table->json('compliance_violations')->nullable();
            $table->string('ai_provider')->nullable();
            $table->string('ai_model')->nullable();
            $table->string('prompt_version')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id'], 'review_trainings_tenant_location_unique');
        });

        Schema::create('review_training_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_training_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['review_training_id', 'user_id'], 'review_training_completions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_training_completions');
        Schema::dropIfExists('review_trainings');
        Schema::dropIfExists('review_reminder_occurrences');
        Schema::dropIfExists('review_reminders');
    }
};
