<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_category_labels', function (Blueprint $table) {
            $table->id();
            $table->string('canonical_id', 160);
            $table->string('region', 8);
            $table->string('language', 8);
            $table->string('localized_label', 255);
            $table->string('original_label', 255)->nullable();
            $table->string('source', 40);
            $table->json('payload')->nullable();
            $table->timestamp('observed_at')->nullable();
            $table->timestamps();

            $table->unique(['canonical_id', 'region', 'language'], 'gcat_label_unique');
            $table->index(['region', 'language']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_category_labels');
    }
};
