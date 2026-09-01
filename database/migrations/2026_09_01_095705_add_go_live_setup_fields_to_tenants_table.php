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
        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignId('operations_default_owner_user_id')->nullable()->after('domain')->constrained('users')->nullOnDelete();
            $table->string('go_live_state')->nullable()->after('operations_default_owner_user_id');
            $table->timestamp('go_live_at')->nullable()->after('go_live_state');
            $table->timestamp('activation_started_at')->nullable()->after('go_live_at');
            $table->timestamp('activation_completed_at')->nullable()->after('activation_started_at');
            $table->string('setup_profile')->nullable()->after('activation_completed_at');
            $table->json('activation_progress')->nullable()->after('setup_profile');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operations_default_owner_user_id');
            $table->dropColumn(['go_live_state', 'go_live_at', 'activation_started_at', 'activation_completed_at', 'setup_profile', 'activation_progress']);
        });
    }
};
