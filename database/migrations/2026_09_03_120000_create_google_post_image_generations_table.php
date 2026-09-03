<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_post_image_generations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('post_id');
            $table->uuid('request_token')->unique();
            $table->string('context_fingerprint', 64)->nullable();
            $table->string('status', 20)->default('queued')->index();
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_category', 50)->nullable();
            $table->string('generated_image_path')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id']);
            $table->index(['post_id', 'status']);
            $table->index(['post_id', 'request_token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_post_image_generations');
    }
};
