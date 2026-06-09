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
        Schema::table('reputation_tasks', function (Blueprint $table) {
            $table->foreignId('completed_by_user_id')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
            $table->foreignId('reopened_by_user_id')->nullable()->after('completed_by_user_id')->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('reopened_by_user_id');
            $table->text('completion_note')->nullable()->after('proof_upload_path');
            $table->text('reopen_note')->nullable()->after('completion_note');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reputation_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('completed_by_user_id');
            $table->dropConstrainedForeignId('reopened_by_user_id');
            $table->dropColumn([
                'reopened_at',
                'completion_note',
                'reopen_note',
            ]);
        });
    }
};
