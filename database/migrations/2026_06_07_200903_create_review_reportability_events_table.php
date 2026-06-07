<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'review_reportability_events';

    private const FOREIGN_KEYS = [
        'review_reportability_analysis_id' => ['review_reportability_analyses', 'rra_events_analysis_idx', 'rra_events_analysis_fk', 'cascade'],
        'tenant_id' => ['tenants', 'rra_events_tenant_idx', 'rra_events_tenant_fk', 'cascade'],
        'location_id' => ['locations', 'rra_events_location_idx', 'rra_events_location_fk', 'set null'],
        'review_id' => ['reviews', 'rra_events_review_idx', 'rra_events_review_fk', 'cascade'],
        'user_id' => ['users', 'rra_events_user_idx', 'rra_events_user_fk', 'set null'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            $this->repairExistingTable();

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_reportability_analysis_id');
            $table->foreignId('tenant_id');
            $table->foreignId('location_id')->nullable();
            $table->foreignId('review_id');
            $table->foreignId('user_id')->nullable();
            $table->string('event_type');
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->string('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('review_reportability_analysis_id', 'rra_events_analysis_idx');
            $table->index('tenant_id', 'rra_events_tenant_idx');
            $table->index('location_id', 'rra_events_location_idx');
            $table->index('review_id', 'rra_events_review_idx');
            $table->index('user_id', 'rra_events_user_idx');
            $table->index('event_type', 'rra_events_type_idx');
            $table->index(['tenant_id', 'review_id'], 'rra_events_tenant_review_idx');

            $table->foreign('review_reportability_analysis_id', 'rra_events_analysis_fk')
                ->references('id')
                ->on('review_reportability_analyses')
                ->cascadeOnDelete();
            $table->foreign('tenant_id', 'rra_events_tenant_fk')
                ->references('id')
                ->on('tenants')
                ->cascadeOnDelete();
            $table->foreign('location_id', 'rra_events_location_fk')
                ->references('id')
                ->on('locations')
                ->nullOnDelete();
            $table->foreign('review_id', 'rra_events_review_fk')
                ->references('id')
                ->on('reviews')
                ->cascadeOnDelete();
            $table->foreign('user_id', 'rra_events_user_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            foreach (self::FOREIGN_KEYS as [, , $foreignKeyName]) {
                if ($this->foreignKeyExists($foreignKeyName)) {
                    Schema::table(self::TABLE, function (Blueprint $table) use ($foreignKeyName) {
                        $table->dropForeign($foreignKeyName);
                    });
                }
            }
        }

        Schema::dropIfExists(self::TABLE);
    }

    private function repairExistingTable(): void
    {
        $this->ensureColumns();

        foreach (self::FOREIGN_KEYS as $column => [$foreignTable, $indexName, $foreignKeyName, $onDelete]) {
            $this->ensureIndex($column, $indexName);
            $this->ensureForeignKey($column, $foreignTable, $foreignKeyName, $onDelete);
        }

        $this->ensureIndex('event_type', 'rra_events_type_idx');
        $this->ensureIndex(['tenant_id', 'review_id'], 'rra_events_tenant_review_idx');
    }

    private function ensureColumns(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABLE, 'id')) {
                $table->id();
            }

            foreach (array_keys(self::FOREIGN_KEYS) as $column) {
                if (! Schema::hasColumn(self::TABLE, $column)) {
                    $table->foreignId($column)->nullable();
                }
            }

            if (! Schema::hasColumn(self::TABLE, 'event_type')) {
                $table->string('event_type')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'from_status')) {
                $table->string('from_status')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'to_status')) {
                $table->string('to_status')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'message')) {
                $table->string('message')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'metadata')) {
                $table->json('metadata')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'created_at')) {
                $table->timestamp('created_at')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'updated_at')) {
                $table->timestamp('updated_at')->nullable();
            }
        });
    }

    private function ensureIndex(string|array $columns, string $indexName): void
    {
        if ($this->indexExists($columns, $indexName)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($columns, $indexName) {
            $table->index($columns, $indexName);
        });
    }

    private function ensureForeignKey(string $column, string $foreignTable, string $foreignKeyName, string $onDelete): void
    {
        if ($this->foreignKeyExists($foreignKeyName) || $this->foreignKeyExists([$column])) {
            return;
        }

        try {
            Schema::table(self::TABLE, function (Blueprint $table) use ($column, $foreignTable, $foreignKeyName, $onDelete) {
                $definition = $table->foreign($column, $foreignKeyName)
                    ->references('id')
                    ->on($foreignTable);

                if ($onDelete === 'cascade') {
                    $definition->cascadeOnDelete();
                } else {
                    $definition->nullOnDelete();
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function indexExists(string|array $columns, string $indexName): bool
    {
        try {
            return Schema::hasIndex(self::TABLE, $indexName) || Schema::hasIndex(self::TABLE, (array) $columns);
        } catch (Throwable) {
            return false;
        }
    }

    private function foreignKeyExists(string|array $foreignKey): bool
    {
        try {
            if (Schema::hasForeignKey(self::TABLE, $foreignKey)) {
                return true;
            }
        } catch (Throwable) {
            //
        }

        if (DB::getDriverName() !== 'mysql') {
            return false;
        }

        return $this->mysqlForeignKeyExists($foreignKey);
    }

    private function mysqlForeignKeyExists(string|array $foreignKey): bool
    {
        $query = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', self::TABLE)
            ->whereNotNull('REFERENCED_TABLE_NAME');

        if (is_array($foreignKey)) {
            $query->whereIn('COLUMN_NAME', $foreignKey);
        } else {
            $query->where('CONSTRAINT_NAME', $foreignKey);
        }

        return $query->exists();
    }
};
