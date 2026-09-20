<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 29E — the customer can add their own idea.
     *
     * `origin` keeps that authoritative input distinct from Greplio's own
     * suggestions, `customer_notes` carries the optional note the customer
     * typed, and the strategy fields may stay empty until (and unless) Greplio
     * has something honest to add.
     */
    public function up(): void
    {
        Schema::table('content_ideas', function (Blueprint $table): void {
            $table->string('origin')->default('greplio')->index()->after('idea_key');
            $table->text('customer_notes')->nullable()->after('origin');
            $table->text('why_now')->nullable()->change();
            $table->text('content_angle')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('content_ideas', function (Blueprint $table): void {
            $table->dropColumn(['origin', 'customer_notes']);
        });
    }
};
