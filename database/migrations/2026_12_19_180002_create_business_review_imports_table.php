<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_review_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('provider_import_id')->nullable();
            $table->string('status', 40)->default('pending');
            $table->unsignedInteger('requested_count')->default(50);
            $table->unsignedInteger('imported_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'status'], 'business_review_imports_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_review_imports');
    }
};
