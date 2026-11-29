<?php

namespace App\Models;

use App\Enums\SyncMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TableMapping extends Model
{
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

    public function sheetTab(): BelongsTo
    {
        return $this->belongsTo(SheetTab::class);
    }

    public function columnMappings(): HasMany
    {
        return $this->hasMany(ColumnMapping::class);
    }
}
