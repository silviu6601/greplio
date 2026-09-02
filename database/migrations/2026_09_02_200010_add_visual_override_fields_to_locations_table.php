<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 20C — optional location-level visual override. Location inherits
     * the business profile unless the override is enabled; values express
     * subtle mood/season/environment, never fabricated premises.
     */
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->boolean('visual_use_business_profile')->default(true);
            $table->string('visual_mood', 80)->nullable();
            $table->string('visual_environment', 80)->nullable();
            $table->text('visual_notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->dropColumn([
                'visual_use_business_profile',
                'visual_mood',
                'visual_environment',
                'visual_notes',
            ]);
        });
    }
};
