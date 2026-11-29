<?php

namespace App\Services\Sync;

use App\Enums\DataType;
use App\Enums\SyncMode;
use App\Enums\SyncStatus;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\SyncRun;
use App\Models\TableMapping;
use App\Services\Google\GoogleSheetsClient;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Google\Service\Exception as GoogleException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

readonly class SpreadsheetImporter
{
    private const int CHUNK_SIZE = 500;

    private const array RAW_VALUES = [
        'valueRenderOption' => 'UNFORMATTED_VALUE',
        'dateTimeRenderOption' => 'SERIAL_NUMBER',
    ];

    public function __construct(
        private GoogleSheetsClient $sheets,
        private SchemaSynchronizer $schema,
    ) {
    }

    /**
     * Import a spreadsheet and log the result as a sync run.
     *
     * @param Spreadsheet $spreadsheet
     * @param SyncRun|null $run
     * @return SyncRun
     */
    public function import(Spreadsheet $spreadsheet, ?SyncRun $run = null): SyncRun
    {
        $attributes = [
            'status' => SyncStatus::RUNNING,
            'started_at' => now(),
        ];

        $run?->update($attributes);
        $run ??= $spreadsheet->syncRuns()->create($attributes);

        $rowsRead = 0;
        $rowsWritten = 0;
        $columnsAdded = [];
        $warnings = [];

        try {
            $tabs = $spreadsheet->tabs()
                ->where('is_active', true)
                ->with(['tableMappings' => fn($query) => $query->where('is_active', true)->with('columnMappings')])
                ->get();

            foreach ($tabs as $tab) {
                $rows = $this->sheets->values($spreadsheet->google_spreadsheet_id, $tab->tab_name, self::RAW_VALUES);
                $header = $this->headerIndex($rows[$tab->header_row - 1] ?? []);
                $data = array_slice($rows, $tab->header_row);

                $rowsRead += count($data);

                foreach ($tab->tableMappings as $mapping) {
                    foreach ($this->schema->sync($mapping) as $column) {
                        $columnsAdded[] = "{$mapping->tableName()}.{$column}";
                    }

                    $positions = $this->columnPositions($mapping, $header, $tab);

                    foreach ($mapping->columnMappings as $column) {
                        if (!isset($positions[$column->target_column])) {
                            $result = $mapping->sync_mode === SyncMode::UPSERT ? 'existing values were kept' : 'imported as empty';
                            $warnings[] = "Column [{$column->source_column}] not found in tab [{$tab->tab_name}], {$mapping->tableName()}.{$column->target_column}: {$result}.";
                        }
                    }

                    $records = $this->buildRecords($mapping, $positions, $data, $spreadsheet, $tab);
                    $rowsWritten += $this->write($mapping, $records, array_keys($positions), $spreadsheet, $tab);
                }
            }

            $run->update([
                'status' => SyncStatus::SUCCESS,
                'rows_read' => $rowsRead,
                'rows_written' => $rowsWritten,
                'columns_added' => $columnsAdded ?: null,
                'warnings' => $warnings ?: null,
                'finished_at' => now(),
            ]);

            $spreadsheet->update(['last_synced_at' => now()]);
        } catch (Throwable $e) {
            $run->update([
                'status' => SyncStatus::FAILED,
                'rows_read' => $rowsRead,
                'rows_written' => $rowsWritten,
                'columns_added' => $columnsAdded ?: null,
                'warnings' => $warnings ?: null,
                'error' => $this->errorMessage($e),
                'finished_at' => now(),
            ]);

            Log::error("Sync of spreadsheet [{$spreadsheet->name}] failed.", ['exception' => $e]);
        }

        return $run;
    }

    /**
     * Map header names to their column position.
     *
     * @param array $headerRow
     * @return array<string, int>
     */
    private function headerIndex(array $headerRow): array
    {
        $index = [];

        foreach ($headerRow as $position => $name) {
            $index[$this->normalize((string) $name)] ??= $position;
        }

        return $index;
    }

    /**
     * Get the sheet position of each mapped column found in the sheet.
     *
     * @param TableMapping $mapping
     * @param array<string, int> $header
     * @param SheetTab $tab
     * @return array<string, int>
     */
    private function columnPositions(TableMapping $mapping, array $header, SheetTab $tab): array
    {
        $positions = [];

        foreach ($mapping->columnMappings as $column) {
            $position = $header[$this->normalize($column->source_column)] ?? null;

            if ($position !== null) {
                $positions[$column->target_column] = $position;

                continue;
            }

            if ($mapping->sync_mode === SyncMode::UPSERT && in_array($column->target_column, $mapping->unique_keys, true)) {
                throw new RuntimeException("Key column [{$column->source_column}] not found in tab [{$tab->tab_name}].");
            }

            if (!$column->is_nullable) {
                throw new RuntimeException("Required column [{$column->source_column}] not found in tab [{$tab->tab_name}].");
            }
        }

        return $positions;
    }

    /**
     * Build the DB records for a table mapping.
     *
     * @param TableMapping $mapping
     * @param array<string, int> $positions
     * @param array $data
     * @param Spreadsheet $spreadsheet
     * @param SheetTab $tab
     * @return list<array<string, mixed>>
     */
    private function buildRecords(TableMapping $mapping, array $positions, array $data, Spreadsheet $spreadsheet, SheetTab $tab): array
    {
        $columns = $mapping->columnMappings->filter(fn($column) => isset($positions[$column->target_column]));
        $syncedAt = now();
        $records = [];

        foreach ($data as $row) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $record = [
                'source_spreadsheet_id' => $spreadsheet->id,
                'source_tab' => $tab->tab_name,
                'synced_at' => $syncedAt,
            ];

            foreach ($columns as $column) {
                $value = $this->cast($row[$positions[$column->target_column]] ?? null, $column->data_type);

                if ($value === null && !$column->is_nullable) {
                    continue 2;
                }

                $record[$column->target_column] = $value;
            }

            if ($mapping->sync_mode === SyncMode::UPSERT && $this->hasEmptyKey($record, $mapping->unique_keys)) {
                continue;
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * Write the records to the target table.
     *
     * @param TableMapping $mapping
     * @param list<array<string, mixed>> $records
     * @param list<string> $columns
     * @param Spreadsheet $spreadsheet
     * @param SheetTab $tab
     * @return int
     * @throws Throwable
     */
    private function write(TableMapping $mapping, array $records, array $columns, Spreadsheet $spreadsheet, SheetTab $tab): int
    {
        $table = $mapping->tableName();

        DB::transaction(function () use ($mapping, $records, $columns, $spreadsheet, $tab, $table) {
            if ($mapping->sync_mode === SyncMode::REPLACE) {
                DB::table($table)
                    ->where('source_spreadsheet_id', $spreadsheet->id)
                    ->where('source_tab', $tab->tab_name)
                    ->delete();
            }

            foreach (array_chunk($records, self::CHUNK_SIZE) as $chunk) {
                if ($mapping->sync_mode === SyncMode::UPSERT) {
                    DB::table($table)->upsert(
                        $chunk,
                        ['source_spreadsheet_id', 'source_tab', ...$mapping->unique_keys],
                        [...$columns, 'synced_at'],
                    );
                } else {
                    DB::table($table)->insert($chunk);
                }
            }
        });

        return count($records);
    }

    /**
     * Cast a sheet value to the column's data type.
     *
     * @param mixed $raw
     * @param DataType $type
     * @return mixed
     */
    private function cast(mixed $raw, DataType $type): mixed
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }

        return match ($type) {
            DataType::STRING => mb_substr(trim((string) $raw), 0, 255),
            DataType::TEXT => trim((string) $raw),
            DataType::INTEGER => is_numeric($raw) ? (int) round((float) $raw) : null,
            DataType::DECIMAL => is_numeric($raw) ? round((float) $raw, 2) : null,
            DataType::BOOLEAN => is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            DataType::DATE => $this->toDate($raw)?->toDateString(),
            DataType::DATETIME => $this->toDate($raw)?->toDateTimeString(),
        };
    }

    /**
     * Parse a date from a Google serial number or a text cell.
     *
     * @param mixed $raw
     * @return CarbonImmutable|null
     */
    private function toDate(mixed $raw): ?CarbonImmutable
    {
        if (is_numeric($raw)) {
            return CarbonImmutable::create(1899, 12, 30)->addSeconds((int) round((float) $raw * 86400));
        }

        try {
            return CarbonImmutable::parse((string) $raw);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * Normalize a header name to snake case.
     *
     * @param string $name
     * @return string
     */
    private function normalize(string $name): string
    {
        return preg_replace('/[\s\-]+/', '_', mb_strtolower(trim($name)));
    }

    /**
     * Check if every cell of a row is empty.
     *
     * @param array $row
     * @return bool
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if any unique key of a record is empty.
     *
     * @param array<string, mixed> $record
     * @param list<string> $keys
     * @return bool
     */
    private function hasEmptyKey(array $record, array $keys): bool
    {
        foreach ($keys as $key) {
            if ($record[$key] === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get a short error message.
     *
     * @param Throwable $e
     * @return string
     */
    private function errorMessage(Throwable $e): string
    {
        if ($e instanceof GoogleException) {
            return "Google API error {$e->getCode()}: " . ($e->getErrors()[0]['message'] ?? $e->getMessage());
        }

        return $e->getMessage();
    }
}
