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
        Schema::table('weekly_reports', function (Blueprint $table) {
            $table->string('material_fingerprint')->nullable()->after('generated_at');
            $table->json('facts')->nullable()->after('material_fingerprint');
            $table->string('lifecycle_window')->nullable()->after('facts');
            $table->string('status')->default('current')->after('lifecycle_window');
            $table->boolean('ai_used')->default(false)->after('status');
            $table->string('ai_model')->nullable()->after('ai_used');

            $table->index('material_fingerprint');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('weekly_reports', function (Blueprint $table) {
            $table->dropIndex(['material_fingerprint']);
            $table->dropColumn([
                'material_fingerprint',
                'facts',
                'lifecycle_window',
                'status',
                'ai_used',
                'ai_model',
            ]);
        });
    }
};
