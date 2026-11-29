<?php

namespace App\Models;

use App\Enums\SyncStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'spreadsheet_id',
        'status',
        'rows_read',
        'rows_written',
        'columns_added',
        'warnings',
        'error',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SyncStatus::class,
            'columns_added' => 'array',
            'warnings' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Scope to queued or running syncs from the last 30 minutes.
     *
     * @param Builder $query
     * @return void
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [SyncStatus::QUEUED, SyncStatus::RUNNING])
            ->where('started_at', '>=', now()->subMinutes(30));
    }

    /**
     * Check if the run is queued or running.
     *
     * @return bool
     */
    public function isPending(): bool
    {
        return in_array($this->status, [SyncStatus::QUEUED, SyncStatus::RUNNING], true)
            && $this->started_at->gte(now()->subMinutes(30));
    }

    public function spreadsheet(): BelongsTo
    {
        return $this->belongsTo(Spreadsheet::class);
    }
}
