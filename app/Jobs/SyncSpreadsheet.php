<?php

namespace App\Jobs;

use App\Enums\SyncStatus;
use App\Models\Spreadsheet;
use App\Models\SyncRun;
use App\Services\Sync\SpreadsheetImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncSpreadsheet implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Spreadsheet $spreadsheet,
        public SyncRun     $run,
    )
    {
    }

    /**
     * Create a queued run and dispatch the job, unless a sync is already pending.
     *
     * @param Spreadsheet $spreadsheet
     * @return SyncRun|null
     */
    public static function start(Spreadsheet $spreadsheet): ?SyncRun
    {
        if ($spreadsheet->syncRuns()->pending()->exists()) {
            return null;
        }

        $run = $spreadsheet->syncRuns()->create([
            'status' => SyncStatus::QUEUED,
            'started_at' => now(),
        ]);

        self::dispatch($spreadsheet, $run);

        return $run;
    }

    /**
     * Execute the job.
     *
     * @param SpreadsheetImporter $importer
     * @return void
     */
    public function handle(SpreadsheetImporter $importer): void
    {
        $importer->import($this->spreadsheet, $this->run);
    }

    /**
     * Mark the run as failed when the job fails.
     *
     * @param Throwable|null $e
     * @return void
     */
    public function failed(?Throwable $e): void
    {
        $this->run->update([
            'status' => SyncStatus::FAILED,
            'error' => $e?->getMessage() ?? 'The sync job failed.',
            'finished_at' => now(),
        ]);
    }
}
