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
     * Import all active tabs and mappings of a spreadsheet and log the result as a sync run.
     * Errors are caught and stored on the run, so one broken spreadsheet doesn't stop the others.
     *
     * @param Spreadsheet $spreadsheet
     * @return SyncRun
     */
    public function import(Spreadsheet $spreadsheet): SyncRun
    {
        $run = $spreadsheet->syncRuns()->create([
            'status' => SyncStatus::RUNNING,
            'started_at' => now(),
        ]);

        $rowsRead = 0;
        $rowsWritten = 0;
        $columnsAdded = [];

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

                    $records = $this->buildRecords($mapping, $header, $data, $spreadsheet, $tab);
                    $rowsWritten += $this->write($mapping, $records, $spreadsheet, $tab);
                }
            }

            $run->update([
                'status' => SyncStatus::SUCCESS,
                'rows_read' => $rowsRead,
                'rows_written' => $rowsWritten,
                'columns_added' => $columnsAdded ?: null,
                'finished_at' => now(),
            ]);

            $spreadsheet->update(['last_synced_at' => now()]);
        } catch (Throwable $e) {
            $run->update([
                'status' => SyncStatus::FAILED,
                'rows_read' => $rowsRead,
                'rows_written' => $rowsWritten,
                'columns_added' => $columnsAdded ?: null,
                'error' => $this->errorMessage($e),
                'finished_at' => now(),
            ]);

            Log::error("Sync of spreadsheet [{$spreadsheet->name}] failed.", ['exception' => $e]);
        }

        return $run;
    }

    /**
     * Map normalized header names to their column position, so column order in the sheet doesn't matter.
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
     * Turn sheet rows into DB records for one table mapping.
     * Skips empty rows, rows missing a required value and (for upsert) rows missing a unique key.
     *
     * @param TableMapping $mapping
     * @param array<string, int> $header
     * @param array $data
     * @param Spreadsheet $spreadsheet
     * @param SheetTab $tab
     * @return list<array<string, mixed>>
     */
    private function buildRecords(TableMapping $mapping, array $header, array $data, Spreadsheet $spreadsheet, SheetTab $tab): array
    {
        $positions = [];

        foreach ($mapping->columnMappings as $column) {
            $positions[$column->target_column] = $header[$this->normalize($column->source_column)] ?? null;

            if ($positions[$column->target_column] === null) {
                if ($mapping->sync_mode === SyncMode::UPSERT && in_array($column->target_column, $mapping->unique_keys, true)) {
                    throw new RuntimeException("Key column [{$column->source_column}] not found in tab [{$tab->tab_name}].");
                }

                Log::warning("Column [{$column->source_column}] not found in tab [{$tab->tab_name}] of [{$spreadsheet->name}], importing it as empty.");
            }
        }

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

            foreach ($mapping->columnMappings as $column) {
                $position = $positions[$column->target_column];
                $value = $this->cast($position === null ? null : ($row[$position] ?? null), $column->data_type);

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
     * Write records to the target table according to the mapping's sync mode.
     * Runs in its own transaction, after the schema sync (MySQL commits DDL immediately).
     *
     * @param TableMapping $mapping
     * @param list<array<string, mixed>> $records
     * @param Spreadsheet $spreadsheet
     * @param SheetTab $tab
     * @return int
     * @throws Throwable
     */
    private function write(TableMapping $mapping, array $records, Spreadsheet $spreadsheet, SheetTab $tab): int
    {
        $table = $mapping->tableName();

        DB::transaction(function () use ($mapping, $records, $spreadsheet, $tab, $table) {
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
                        [...$mapping->columnMappings->pluck('target_column')->all(), 'synced_at'],
                    );
                } else {
                    DB::table($table)->insert($chunk);
                }
            }
        });

        return count($records);
    }

    /**
     * Cast a raw sheet value to the column's data type; returns null for empty or invalid values.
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
     * Parse a date from a Google serial number (days since 1899-12-30) or from a text cell.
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
     * Normalize a header name: trim, lowercase, spaces and dashes to underscores ("Product Name" -> "product_name").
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
     * Check if any unique key of a record is empty (MySQL treats NULLs as distinct, so upsert would duplicate it).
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
     * Short, readable error message; Google API errors come as a JSON blob otherwise.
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
