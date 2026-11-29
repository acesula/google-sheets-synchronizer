<?php

namespace App\Services\Google;

use Google\Service\Exception;
use Google\Service\Sheets;

readonly class GoogleSheetsClient
{
    public function __construct(private Sheets $sheets) {

    }

    /**
     * Names of all tabs in a spreadsheet.
     *
     * @return list<string>
     * @throws Exception
     */
    public function sheetTitles(string $spreadsheetId): array
    {
        $spreadsheet = $this->sheets->spreadsheets->get($spreadsheetId);

        return array_map(
            fn ($sheet) => $sheet->getProperties()->getTitle(),
            $spreadsheet->getSheets(),
        );
    }

    /**
     * Values in a given range of a spreadsheet.
     *
     * @param string $spreadsheetId
     * @param string $range
     * @param array $params
     * @return list<list<mixed>>
     * @throws Exception
     */
    public function values(string $spreadsheetId, string $range, array $params = []): array
    {
        return $this->sheets->spreadsheets_values
            ->get($spreadsheetId, $range, $params)
            ->getValues() ?? [];
    }

    /**
     * Get the service account email.
     *
     * @return string|null
     */
    public function serviceAccountEmail(): ?string
    {
        return $this->sheets->getClient()->getConfig('client_email');
    }

    /**
     * Extract the spreadsheet ID from a URL or return the ID if it's already provided.
     *
     * @param string $urlOrId
     * @return string
     */
    public static function extractId(string $urlOrId): string
    {
        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $urlOrId, $m)) {
            return $m[1];
        }

        return trim($urlOrId);
    }
}
