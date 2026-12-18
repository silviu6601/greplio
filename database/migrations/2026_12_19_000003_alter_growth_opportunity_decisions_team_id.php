<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $database = DB::getDatabaseName();
        $hasForeign = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $database)
            ->where('CONSTRAINT_NAME', 'growth_opportunity_decisions_team_id_foreign')
            ->exists();

        if ($hasForeign) {
            DB::statement('ALTER TABLE growth_opportunity_decisions DROP FOREIGN KEY growth_opportunity_decisions_team_id_foreign');
            DB::statement('ALTER TABLE growth_opportunity_decisions MODIFY team_id varchar(128) NULL');
        }
    }

    public function down(): void
    {
        Schema::table('growth_opportunity_decisions', function (Blueprint $table) {
            $table->unsignedBigInteger('team_id')->nullable()->change();
            $table->foreign('team_id')->references('id')->on('teams')->nullOnDelete();
        });
    }
};
