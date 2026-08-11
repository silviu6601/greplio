<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_working_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('timezone')->nullable();
            $table->boolean('monday_enabled')->default(false);
            $table->time('monday_start_time')->nullable();
            $table->time('monday_end_time')->nullable();
            $table->boolean('tuesday_enabled')->default(false);
            $table->time('tuesday_start_time')->nullable();
            $table->time('tuesday_end_time')->nullable();
            $table->boolean('wednesday_enabled')->default(false);
            $table->time('wednesday_start_time')->nullable();
            $table->time('wednesday_end_time')->nullable();
            $table->boolean('thursday_enabled')->default(false);
            $table->time('thursday_start_time')->nullable();
            $table->time('thursday_end_time')->nullable();
            $table->boolean('friday_enabled')->default(false);
            $table->time('friday_start_time')->nullable();
            $table->time('friday_end_time')->nullable();
            $table->boolean('saturday_enabled')->default(false);
            $table->time('saturday_start_time')->nullable();
            $table->time('saturday_end_time')->nullable();
            $table->boolean('sunday_enabled')->default(false);
            $table->time('sunday_start_time')->nullable();
            $table->time('sunday_end_time')->nullable();
            $table->boolean('enabled')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_working_schedules');
    }
};
