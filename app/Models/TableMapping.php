<?php

namespace App\Models;

use App\Enums\SyncMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TableMapping extends Model
{
    /** Prefix for imported tables. */
    public const TABLE_PREFIX = 'sheet_';

    protected $fillable = [
        'sheet_tab_id',
        'target_table',
        'unique_keys',
        'sync_mode',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unique_keys' => 'array',
            'sync_mode' => SyncMode::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the table name with the prefix.
     */
    public function tableName(): string
    {
        return self::TABLE_PREFIX.$this->target_table;
    }

    public function sheetTab(): BelongsTo
    {
        return $this->belongsTo(SheetTab::class);
    }

    public function columnMappings(): HasMany
    {
        return $this->hasMany(ColumnMapping::class);
    }
}
