<?php

namespace App\Console\Commands;

use App\Enums\SyncStatus;
use App\Jobs\SyncSpreadsheet;
use App\Models\Spreadsheet;
use App\Services\Google\GoogleSheetsClient;
use App\Services\Sync\SpreadsheetImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

#[Signature('sheets:sync
    {spreadsheet? : Sync only this spreadsheet (DB id, Google ID or URL)}
    {--queue : Queue one background job per spreadsheet instead of syncing here}')]
#[Description('Import all active Google Sheets into the database according to their mappings.')]
class SheetsSync extends Command
{
    /**
     * Execute the console command.
     *
     * @param SpreadsheetImporter $importer
     * @return int
     */
    public function handle(SpreadsheetImporter $importer): int
    {
        $spreadsheets = $this->spreadsheets();

        if ($spreadsheets->isEmpty()) {
            $this->warn('No spreadsheets to sync.');

            return $this->argument('spreadsheet') ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('queue')) {
            return $this->queue($spreadsheets);
        }

        $results = [];
        $warnings = [];
        $failed = false;

        foreach ($spreadsheets as $spreadsheet) {
            $this->line("Syncing {$spreadsheet->name}...");

            $run = $importer->import($spreadsheet);
            $failed = $failed || $run->status === SyncStatus::FAILED;

            foreach ($run->warnings ?? [] as $warning) {
                $warnings[] = "{$spreadsheet->name}: {$warning}";
            }

            $results[] = [
                $spreadsheet->name,
                $run->status->value,
                $run->rows_read,
                $run->rows_written,
                implode(', ', $run->columns_added ?? []),
                $run->error,
            ];
        }

        $this->table(['Spreadsheet', 'Status', 'Rows read', 'Rows written', 'Columns added', 'Error'], $results);

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Queue a sync job for each spreadsheet.
     *
     * @param Collection<int, Spreadsheet> $spreadsheets
     * @return int
     */
    private function queue(Collection $spreadsheets): int
    {
        foreach ($spreadsheets as $spreadsheet) {
            SyncSpreadsheet::start($spreadsheet)
                ? $this->line("Queued {$spreadsheet->name}.")
                : $this->warn("Skipped {$spreadsheet->name}: a sync is already queued or running.");
        }

        return self::SUCCESS;
    }

    /**
     * Get the spreadsheets to sync.
     *
     * @return Collection<int, Spreadsheet>
     */
    private function spreadsheets(): Collection
    {
        $given = $this->argument('spreadsheet');

        if ($given === null) {
            return Spreadsheet::where('is_active', true)->get();
        }

        return Spreadsheet::where('google_spreadsheet_id', GoogleSheetsClient::extractId($given))
            ->when(ctype_digit($given), fn($query) => $query->orWhere('id', $given))
            ->get();
    }
}
