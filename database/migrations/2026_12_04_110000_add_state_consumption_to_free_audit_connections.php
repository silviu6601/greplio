<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('free_audit_connections', function (Blueprint $table) {
            $table->timestamp('state_consumed_at')->nullable()->after('connected_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('free_audit_connections', function (Blueprint $table) {
            $table->dropIndex(['state_consumed_at']);
            $table->dropColumn('state_consumed_at');
        });
    }
};
