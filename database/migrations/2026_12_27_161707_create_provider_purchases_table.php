<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_purchases', function (Blueprint $table) {
            $table->id();
            // Unique while a purchase may still be reused; cleared when it is superseded, so history is kept.
            $table->char('active_key', 64)->nullable()->unique();
            $table->char('request_hash', 64)->index();
            $table->string('provider', 30)->default('dataforseo');
            $table->string('endpoint', 120);
            $table->json('params');
            // Stated explicitly: APP_ENV does not tell the deployments apart.
            $table->string('project', 40);
            $table->string('environment', 20);
            $table->string('reference', 100)->nullable()->index();
            $table->string('business', 100)->nullable();
            // Blank for ordinary work; a label keeps a deliberate re-measurement apart.
            $table->string('period', 40)->default('');
            $table->string('status', 20)->index();
            $table->string('task_id', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(1);
            $table->decimal('estimated_usd', 10, 5)->default(0);
            $table->decimal('cost_usd', 10, 5)->nullable();
            $table->longText('result')->nullable();
            $table->unsignedInteger('reuses')->default(0);
            $table->string('reconciliation', 30)->nullable();
            $table->json('history')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('fetched_at')->nullable();
            // Freshness only: the cost record is kept after the answer expires or is purged.
            $table->timestamp('valid_until')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_purchases');
    }
};
