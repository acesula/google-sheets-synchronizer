<?php

namespace Database\Seeders;

use App\Enums\DataType;
use App\Enums\SyncMode;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use Illuminate\Database\Seeder;

class SheetConfigSeeder extends Seeder
{

    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run(): void
    {
        $salesColumns = [
            'date' => DataType::DATE,
            'product_name' => DataType::STRING,
            'price' => DataType::DECIMAL,
            'amount' => DataType::INTEGER,
        ];

        $stores = [
            'Sales – Store A' => ['1GoQGIe6EXlmZtrJBeLCcBfeyETVmbyd73HR50RjMt6M', $salesColumns],
            'Sales – Store B' => ['1YqlHApnQiGgK_GDNsEFlvSOsI6sl4Q1AYTzaErJX_vU', $salesColumns + ['category' => DataType::STRING]],
            'Sales – Store C' => ['1IwWxwfId4GYn7_6D-6iFNy5yzxtnKysl0xabf24hKXU', $salesColumns],
        ];

        foreach ($stores as $name => [$googleId, $columns]) {
            $spreadsheet = Spreadsheet::updateOrCreate(
                ['google_spreadsheet_id' => $googleId],
                ['name' => $name],
            );

            $tab = $spreadsheet->tabs()->updateOrCreate(['tab_name' => 'Sales']);

            $this->mapping($tab, 'sales', ['date', 'product_name'], $columns);

            if ($name === 'Sales – Store A') {
                $this->mapping($tab, 'products', ['product_name'], [
                    'product_name' => DataType::STRING,
                    'price' => DataType::DECIMAL,
                ]);
            }
        }
    }

    /**
     * Map a sheet tab to a target table with unique keys and column mappings.
     *
     * @param SheetTab $tab
     * @param string $table
     * @param array $uniqueKeys
     * @param array $columns
     * @return void
     */
    private function mapping(SheetTab $tab, string $table, array $uniqueKeys, array $columns): void
    {
        $mapping = $tab->tableMappings()->updateOrCreate(
            ['target_table' => $table],
            ['unique_keys' => $uniqueKeys, 'sync_mode' => SyncMode::UPSERT],
        );

        foreach ($columns as $column => $type) {
            $mapping->columnMappings()->updateOrCreate(
                ['target_column' => $column],
                ['source_column' => $column, 'data_type' => $type],
            );
        }
    }
}
