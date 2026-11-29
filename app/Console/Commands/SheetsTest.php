<?php

namespace App\Console\Commands;

use App\Services\Google\GoogleSheetsClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Google\Service\Exception as GoogleException;

#[Signature('sheets:test {spreadsheet : The spreadsheet ID or URL} {--range=Sales!A1:Z6 : The range to fetch}')]
#[Description('Check that the Google Sheets API is working and that the service account has access to the spreadsheet.')]
class SheetsTest extends Command
{

    /**
     * Execute the console command.
     *
     * @param GoogleSheetsClient $sheets
     * @return int
     */
    public function handle(GoogleSheetsClient $sheets): int
    {
        $id = GoogleSheetsClient::extractId($this->argument('spreadsheet'));

        try {
            $this->info('Tabs: ' . implode(', ', $sheets->sheetTitles($id)));

            $rows = $sheets->values($id, $this->option('range'));
        } catch (GoogleException $e) {
            $this->error("Google API error {$e->getCode()}: ".($e->getErrors()[0]['message'] ?? $e->getMessage()));

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->warn('Range is empty.');

            return self::SUCCESS;
        }

        $header = array_shift($rows);
        $rows = array_map(fn($row) => array_pad($row, count($header), ''), $rows);

        $this->table($header, $rows);

        return self::SUCCESS;
    }
}
