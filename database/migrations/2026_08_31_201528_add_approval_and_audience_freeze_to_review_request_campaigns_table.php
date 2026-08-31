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
        Schema::table('review_request_campaigns', function (Blueprint $table) {
            $table->foreignId('approved_by_user_id')->nullable()->after('created_by_user_id')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
            $table->timestamp('audience_frozen_at')->nullable()->after('approved_at');
            $table->timestamp('campaign_started_at')->nullable()->after('audience_frozen_at');
            $table->timestamp('campaign_completed_at')->nullable()->after('campaign_started_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_request_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropColumn([
                'approved_at',
                'audience_frozen_at',
                'campaign_started_at',
                'campaign_completed_at',
            ]);
        });
    }
};
