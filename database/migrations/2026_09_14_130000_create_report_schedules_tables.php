<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 24H.4.1 — customer-editable automatic report scheduling.
 *
 * Minimal tenant-scoped persistence: the schedule (when/what/scope), its
 * recipient rows, and an occurrence ledger that provides database-level
 * idempotence and per-recipient delivery state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cadence', 16);
            $table->json('weekdays')->nullable();
            $table->unsignedTinyInteger('day_of_week')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->string('send_time', 5)->default('08:00');
            $table->string('timezone', 64);
            $table->string('scope_type', 16)->default('all');
            $table->foreignId('location_group_id')->nullable()->constrained('location_groups')->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->boolean('include_responsible_people')->default(true);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'is_enabled']);
        });

        Schema::create('report_schedule_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_schedule_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_type', 8);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 191)->nullable();
            $table->string('recipient_key', 191);
            $table->timestamps();

            $table->unique(['report_schedule_id', 'recipient_key'], 'report_schedule_recipients_key_unique');
        });

        Schema::create('report_schedule_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('occurrence_key', 32);
            $table->string('status', 16)->default('pending');
            $table->foreignId('weekly_report_id')->nullable()->constrained('weekly_reports')->nullOnDelete();
            $table->json('delivered_recipients')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['report_schedule_id', 'occurrence_key'], 'report_schedule_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedule_occurrences');
        Schema::dropIfExists('report_schedule_recipients');
        Schema::dropIfExists('report_schedules');
    }
};
