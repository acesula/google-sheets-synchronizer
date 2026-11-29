<?php

namespace App\Services\Sync;

use App\Enums\DataType;
use App\Enums\SyncMode;
use App\Models\ColumnMapping;
use App\Models\TableMapping;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SchemaSynchronizer
{
    public const string IDENTIFIER = '/^[a-z][a-z0-9_]{0,49}$/';

    public const array BASE_COLUMNS = ['id', 'source_spreadsheet_id', 'source_tab', 'synced_at'];

    /**
     * Synchronize the database schema for a given table mapping.
     * Creates or alters the target table to match the mapping's column definitions and ensures the unique index is set up correctly for upsert operations.
     *
     * @param TableMapping $mapping
     * @return array
     */
    public function sync(TableMapping $mapping): array
    {
        $table = $mapping->tableName();
        $columns = $mapping->columnMappings;

        $this->validate($mapping);

        if (!Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $blueprint) use ($table, $columns) {
                $blueprint->id();
                $blueprint->unsignedBigInteger('source_spreadsheet_id');
                $blueprint->string('source_tab');

                foreach ($columns as $column) {
                    $this->addColumn($blueprint, $column);
                }

                $blueprint->timestamp('synced_at')->nullable();

                $blueprint->index(['source_spreadsheet_id', 'source_tab'], "{$table}_source_index");
            });

            $added = $columns->pluck('target_column')->all();
        } else {
            $existing = Schema::getColumnListing($table);
            $missing = $columns->reject(fn(ColumnMapping $column) => in_array($column->target_column, $existing, true));

            if ($missing->isNotEmpty()) {
                Schema::table($table, function (Blueprint $blueprint) use ($missing) {
                    foreach ($missing as $column) {
                        $this->addColumn($blueprint, $column);
                    }
                });
            }

            $added = $missing->pluck('target_column')->values()->all();
        }

        $this->syncUniqueIndex($mapping);

        return $added;
    }

    /**
     * Add a column to the blueprint based on the column mapping's data type.
     *
     * @param Blueprint $blueprint
     * @param ColumnMapping $column
     * @return void
     */
    private function addColumn(Blueprint $blueprint, ColumnMapping $column): void
    {
        $name = $column->target_column;

        $definition = match ($column->data_type) {
            DataType::STRING => $blueprint->string($name),
            DataType::TEXT => $blueprint->text($name),
            DataType::INTEGER => $blueprint->bigInteger($name),
            DataType::DECIMAL => $blueprint->decimal($name, 15, 2),
            DataType::BOOLEAN => $blueprint->boolean($name),
            DataType::DATE => $blueprint->date($name),
            DataType::DATETIME => $blueprint->dateTime($name),
        };

        $definition->nullable();
    }

    /**
     * Synchronize the unique index for upsert operations based on the mapping's unique keys.
     *
     * @param TableMapping $mapping
     * @return void
     */
    private function syncUniqueIndex(TableMapping $mapping): void
    {
        if ($mapping->sync_mode !== SyncMode::UPSERT) {
            return;
        }

        $table = $mapping->tableName();
        $name = "{$table}_upsert_unique";
        $wanted = ['source_spreadsheet_id', 'source_tab', ...$mapping->unique_keys];

        $current = collect(Schema::getIndexes($table))->firstWhere('name', $name)['columns'] ?? null;

        if ($current === $wanted) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name, $current, $wanted) {
            if ($current !== null) {
                $blueprint->dropUnique($name);
            }

            $blueprint->unique($wanted, $name);
        });
    }

    /**
     * Validate the mapping's table and column names, unique keys, and data types.
     *
     * @param TableMapping $mapping
     * @return void
     */
    private function validate(TableMapping $mapping): void
    {
        if (!preg_match(self::IDENTIFIER, $mapping->target_table)) {
            throw new InvalidArgumentException("Invalid table name [{$mapping->target_table}].");
        }

        $types = $mapping->columnMappings->pluck('data_type', 'target_column');

        foreach ($types->keys() as $column) {
            if (!preg_match(self::IDENTIFIER, $column)) {
                throw new InvalidArgumentException("Invalid column name [{$column}] in table [{$mapping->target_table}].");
            }

            if (in_array($column, self::BASE_COLUMNS, true)) {
                throw new InvalidArgumentException("Column name [{$column}] is reserved.");
            }
        }

        if ($mapping->sync_mode !== SyncMode::UPSERT) {
            return;
        }

        if (empty($mapping->unique_keys)) {
            throw new InvalidArgumentException("Upsert mapping for [{$mapping->target_table}] needs unique_keys.");
        }

        foreach ($mapping->unique_keys as $key) {
            if (!$types->has($key)) {
                throw new InvalidArgumentException("Unique key [{$key}] is not a mapped column of [{$mapping->target_table}].");
            }

            if ($types[$key] === DataType::TEXT) {
                throw new InvalidArgumentException("Unique key [{$key}] can't be a text column (MySQL can't index it).");
            }
        }
    }
}
