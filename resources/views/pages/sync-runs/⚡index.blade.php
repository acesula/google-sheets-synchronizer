<?php

use App\Models\SyncRun;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Sync runs')] class extends Component {
    use WithPagination;

    /**
     * Sync runs, newest first.
     */
    #[Computed]
    public function runs(): LengthAwarePaginator
    {
        return SyncRun::with('spreadsheet')->latest('started_at')->latest('id')->paginate(20);
    }
}; ?>

<section class="w-full">
    <x-page-heading :heading="__('Sync runs')" :subheading="__('History of every import, scheduled or manual')" />

    <flux:table :paginate="$this->runs">
        <flux:table.columns>
            <flux:table.column>{{ __('Spreadsheet') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column>{{ __('Started') }}</flux:table.column>
            <flux:table.column>{{ __('Duration') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Rows read') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Rows written') }}</flux:table.column>
            <flux:table.column>{{ __('Details') }}</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->runs as $run)
                <flux:table.row :key="$run->id">
                    <flux:table.cell variant="strong">
                        <flux:link :href="route('spreadsheets.show', $run->spreadsheet_id)" wire:navigate>{{ $run->spreadsheet->name }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell><x-sync-status :status="$run->status" /></flux:table.cell>
                    <flux:table.cell>{{ $run->started_at->format('Y-m-d H:i:s') }}</flux:table.cell>
                    <flux:table.cell>{{ $run->finished_at ? round($run->started_at->diffInSeconds($run->finished_at), 1) . ' s' : '—' }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $run->rows_read }}</flux:table.cell>
                    <flux:table.cell align="end">{{ $run->rows_written }}</flux:table.cell>
                    <flux:table.cell class="max-w-md whitespace-normal">
                        @if ($run->error)
                            <span class="text-red-600 dark:text-red-400">{{ $run->error }}</span>
                        @elseif ($run->columns_added)
                            {{ __('Columns added: :columns', ['columns' => implode(', ', $run->columns_added)]) }}
                        @else
                            —
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">{{ __('No syncs yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</section>
