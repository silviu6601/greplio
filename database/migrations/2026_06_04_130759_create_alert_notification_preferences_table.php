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
        Schema::create('alert_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('preference_scope_key');
            $table->string('channel');
            $table->string('alert_type');
            $table->boolean('enabled')->default(false);
            $table->text('destination')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'preference_scope_key', 'channel', 'alert_type'], 'anp_unique_scope_channel_type');
            $table->index(['tenant_id', 'channel']);
            $table->index(['tenant_id', 'alert_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alert_notification_preferences');
    }
};
