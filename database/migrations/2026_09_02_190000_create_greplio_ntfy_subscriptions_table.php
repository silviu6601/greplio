<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 20B — Greplio-side mapping for the optional Mobile App (ntfy)
     * channel.
     *
     * This table intentionally stores NO credential material. The ntfy
     * server owns the identity, password and ACL; Greplio only keeps the
     * opaque identity/topic reference, a credential_reference label used for
     * diagnostics, and connection lifecycle timestamps.
     */
    public function up(): void
    {
        Schema::create('greplio_ntfy_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ntfy_username', 120);
            $table->string('topic', 160);
            $table->string('topic_hash', 64);
            $table->string('status', 40)->default('active');
            $table->string('credential_reference', 120)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique('ntfy_username');
            $table->unique('topic');
            $table->unique('topic_hash');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('greplio_ntfy_subscriptions');
    }
};
