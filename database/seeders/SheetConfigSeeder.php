<?php

namespace Database\Seeders;

use App\Enums\DataType;
use App\Enums\SyncMode;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use Illuminate\Database\Seeder;

/**
 * Demo config for the 3 "Sales – Store X" sheets.
 *
 * - All stores: tab "Sales" -> table "sales" (columns in different positions per sheet).
 * - Store B also maps "category"  -> the column is added to the table automatically.
 * - Store C's "discount" is NOT mapped -> extra sheet columns are ignored
 *   (add the mapping in the UI to demo the automatic ALTER TABLE).
 * - Store A's tab also feeds "products" -> one tab, multiple tables.
 */
class SheetConfigSeeder extends Seeder
{
    public function run(): void
    {
        $salesColumns = [
            'date' => DataType::Date,
            'product_name' => DataType::String,
            'price' => DataType::Decimal,
            'amount' => DataType::Integer,
        ];

        $stores = [
            'Sales – Store A' => ['1GoQGIe6EXlmZtrJBeLCcBfeyETVmbyd73HR50RjMt6M', $salesColumns],
            'Sales – Store B' => ['1YqlHApnQiGgK_GDNsEFlvSOsI6sl4Q1AYTzaErJX_vU', $salesColumns + ['category' => DataType::String]],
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
                    'product_name' => DataType::String,
                    'price' => DataType::Decimal,
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $uniqueKeys
     * @param  array<string, DataType>  $columns  sheet header => type (same name used for the DB column)
     */
    private function mapping(SheetTab $tab, string $table, array $uniqueKeys, array $columns): void
    {
        $mapping = $tab->tableMappings()->updateOrCreate(
            ['target_table' => $table],
            ['unique_keys' => $uniqueKeys, 'sync_mode' => SyncMode::Upsert],
        );

        foreach ($columns as $column => $type) {
            $mapping->columnMappings()->updateOrCreate(
                ['target_column' => $column],
                ['source_column' => $column, 'data_type' => $type],
            );
        }
    }
}
