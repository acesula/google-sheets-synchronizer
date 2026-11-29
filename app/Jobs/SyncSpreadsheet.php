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
     * Queue a sync of a spreadsheet, unless one is already queued or running.
     * The run is created right away (status "queued"), so the UI can show it before a worker picks it up.
     *
     * @param Spreadsheet $spreadsheet
     * @return SyncRun|null null if a sync of this spreadsheet is already pending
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
     * The job itself died (e.g. timeout or worker killed): mark the run as failed so it doesn't stay "running".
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
