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
        Schema::create('prospect_audit_drafts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('prospect_search_id')->nullable()->constrained('prospect_searches')->nullOnDelete();
            $table->string('anonymous_session_hash', 64)->nullable()->index();
            $table->string('listing_key', 64);
            $table->string('place_id', 255)->nullable();
            $table->string('cid', 255)->nullable();
            $table->string('business_name', 200);
            $table->string('address', 300)->nullable();
            $table->string('category', 120)->nullable();
            $table->string('status', 30)->default('selected')->index();
            $table->json('keywords')->nullable();
            $table->json('geo_area')->nullable();
            $table->json('source_metadata')->nullable();
            $table->foreignId('report_id')->nullable()->constrained('prospect_reports')->nullOnDelete();
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['anonymous_session_hash', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('prospect_audit_drafts');
    }
};
