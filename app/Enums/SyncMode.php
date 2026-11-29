<?php

namespace App\Enums;

enum SyncMode: string
{
    case UPSERT = 'upsert';

    case APPEND = 'append';

    case REPLACE = 'replace';

    /**
     * Short name for the UI.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::UPSERT => __('Upsert'),
            self::APPEND => __('Append'),
            self::REPLACE => __('Replace'),
        };
    }

    /**
     * What a sync does in this mode, for the UI.
     *
     * @return string
     */
    public function description(): string
    {
        return match ($this) {
            self::UPSERT => __('Update existing rows by unique keys, insert new ones.'),
            self::APPEND => __('Always insert all rows, duplicates included.'),
            self::REPLACE => __('Delete this sheet\'s rows from the table, then insert them again.'),
        };
    }
}
