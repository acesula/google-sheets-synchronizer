<?php

use App\Enums\SyncStatus;
use App\Models\Spreadsheet;
use App\Models\SyncRun;
use App\Models\TableMapping;
use App\Services\Sync\SpreadsheetImporter;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    /**
     * Counts for the stat boxes.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function stats(): array
    {
        return [
            'spreadsheets' => Spreadsheet::where('is_active', true)->count(),
            'mappings' => TableMapping::where('is_active', true)->count(),
            'failed' => SyncRun::where('status', SyncStatus::FAILED)->where('started_at', '>=', now()->subDay())->count(),
        ];
    }

    /**
     * Imported tables with their row count (only tables that exist already).
     *
     * @return array<string, int>
     */
    #[Computed]
    public function tables(): array
    {
        return TableMapping::query()
            ->distinct()
            ->orderBy('target_table')
            ->pluck('target_table')
            ->map(fn($table) => TableMapping::TABLE_PREFIX . $table)
            ->filter(fn($table) => Schema::hasTable($table))
            ->mapWithKeys(fn($table) => [$table => DB::table($table)->count()])
            ->all();
    }

    /**
     * Latest 8 sync runs.
     */
    #[Computed]
    public function runs(): Collection
    {
        return SyncRun::with('spreadsheet')->latest('started_at')->latest('id')->limit(8)->get();
    }

    /**
     * Sync all active spreadsheets now, like the daily schedule does.
     */
    public function syncAll(SpreadsheetImporter $importer): void
    {
        $failed = 0;

        foreach (Spreadsheet::where('is_active', true)->get() as $spreadsheet) {
            $failed += $importer->import($spreadsheet)->status === SyncStatus::FAILED ? 1 : 0;
        }

        unset($this->stats, $this->tables, $this->runs);

        $failed === 0
            ? Flux::toast(variant: 'success', text: __('All spreadsheets synced.'))
            : Flux::toast(variant: 'danger', text: __(':count spreadsheet(s) failed, see the sync runs.', ['count' => $failed]));
    }
}; ?>

<section class="w-full">
    <x-page-heading :heading="__('Dashboard')" :subheading="__('Google Sheets are imported every day at :time', ['time' => config('services.google.sync_time')])">
        <x-slot:actions>
            <flux:button variant="primary" icon="arrow-path" wire:click="syncAll">{{ __('Sync all now') }}</flux:button>
        </x-slot:actions>
    </x-page-heading>

    <div class="flex h-full w-full flex-1 flex-col gap-4 rounded-xl">
        <div class="grid auto-rows-min gap-4 md:grid-cols-3">
            <div class="rounded-xl border border-neutral-200 p-6 dark:border-neutral-700">
                <flux:text>{{ __('Active spreadsheets') }}</flux:text>
                <flux:heading size="xl" class="mt-2">{{ $this->stats['spreadsheets'] }}</flux:heading>
            </div>

            <div class="rounded-xl border border-neutral-200 p-6 dark:border-neutral-700">
                <flux:text>{{ __('Active table mappings') }}</flux:text>
                <flux:heading size="xl" class="mt-2">{{ $this->stats['mappings'] }}</flux:heading>
            </div>

            <div class="rounded-xl border border-neutral-200 p-6 dark:border-neutral-700">
                <flux:text>{{ __('Failed syncs (24h)') }}</flux:text>
                <flux:heading size="xl" @class(['mt-2', 'text-red-600 dark:text-red-400' => $this->stats['failed'] > 0])>{{ $this->stats['failed'] }}</flux:heading>
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
            <div class="rounded-xl border border-neutral-200 p-6 lg:col-span-2 dark:border-neutral-700">
                <div class="mb-4 flex items-center justify-between">
                    <flux:heading size="lg">{{ __('Recent syncs') }}</flux:heading>
                    <flux:link :href="route('sync-runs.index')" wire:navigate class="text-sm">{{ __('All runs') }}</flux:link>
                </div>

                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Spreadsheet') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column>{{ __('When') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Rows written') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->runs as $run)
                            <flux:table.row :key="$run->id">
                                <flux:table.cell variant="strong">{{ $run->spreadsheet->name }}</flux:table.cell>
                                <flux:table.cell><x-sync-status :status="$run->status" /></flux:table.cell>
                                <flux:table.cell>{{ $run->started_at->diffForHumans() }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $run->rows_written }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="4">{{ __('No syncs yet.') }}</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>

            <div class="rounded-xl border border-neutral-200 p-6 dark:border-neutral-700">
                <flux:heading size="lg" class="mb-4">{{ __('Imported tables') }}</flux:heading>

                <div class="space-y-3">
                    @forelse ($this->tables as $table => $rows)
                        <div class="flex items-center justify-between">
                            <flux:text variant="strong">{{ $table }}</flux:text>
                            <flux:text>{{ __(':rows rows', ['rows' => number_format($rows)]) }}</flux:text>
                        </div>
                    @empty
                        <flux:text>{{ __('Tables are created on the first sync.') }}</flux:text>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</section>
