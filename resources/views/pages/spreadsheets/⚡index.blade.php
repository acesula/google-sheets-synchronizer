<?php

use App\Jobs\SyncSpreadsheet;
use App\Models\Spreadsheet;
use App\Models\SyncRun;
use App\Services\Google\GoogleSheetsClient;
use Flux\Flux;
use Google\Service\Exception as GoogleException;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Spreadsheets')] class extends Component {
    public string $name = '';
    public string $url = '';

    /**
     * All spreadsheets.
     */
    #[Computed]
    public function spreadsheets(): Collection
    {
        return Spreadsheet::withCount('tabs')->with('latestSyncRun')->orderBy('name')->get();
    }

    /**
     * Check if any sync is queued or running.
     */
    #[Computed]
    public function syncing(): bool
    {
        return SyncRun::pending()->exists();
    }

    /**
     * Email the sheets must be shared with.
     */
    #[Computed]
    public function serviceAccountEmail(): ?string
    {
        return app(GoogleSheetsClient::class)->serviceAccountEmail();
    }

    /**
     * Add a spreadsheet.
     */
    public function create(GoogleSheetsClient $sheets): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'string', 'max:255'],
        ]);

        $googleId = GoogleSheetsClient::extractId($this->url);

        if (Spreadsheet::where('google_spreadsheet_id', $googleId)->exists()) {
            $this->addError('url', __('This spreadsheet has already been added.'));

            return;
        }

        try {
            $sheets->sheetTitles($googleId);
        } catch (GoogleException $e) {
            $this->addError('url', __('Can\'t open this spreadsheet (:code). Check the URL and that it is shared with the service account.', ['code' => $e->getCode()]));

            return;
        }

        $spreadsheet = Spreadsheet::create([
            'name' => $this->name,
            'google_spreadsheet_id' => $googleId,
        ]);

        Flux::toast(variant: 'success', text: __('Spreadsheet added. Now add the tabs to import.'));

        $this->redirectRoute('spreadsheets.show', $spreadsheet, navigate: true);
    }

    /**
     * Queue a sync of one spreadsheet in the background.
     */
    public function sync(int $id): void
    {
        SyncSpreadsheet::start(Spreadsheet::findOrFail($id))
            ? Flux::toast(text: __('Sync started. The status updates when it is done.'))
            : Flux::toast(variant: 'warning', text: __('A sync of this spreadsheet is already queued or running.'));

        unset($this->spreadsheets, $this->syncing);
    }

    /**
     * Pause or resume the daily sync of a spreadsheet.
     */
    public function toggle(int $id): void
    {
        $spreadsheet = Spreadsheet::findOrFail($id);
        $spreadsheet->update(['is_active' => !$spreadsheet->is_active]);
    }

    /**
     * Delete a spreadsheet.
     */
    public function delete(int $id): void
    {
        Spreadsheet::findOrFail($id)->delete();

        Flux::toast(text: __('Spreadsheet deleted.'));
    }
}; ?>

<section class="w-full" @if ($this->syncing) wire:poll.3s @endif>
    <x-page-heading :heading="__('Spreadsheets')" :subheading="__('Google Sheets that are imported every day')">
        <x-slot:actions>
            <flux:modal.trigger name="add-spreadsheet">
                <flux:button variant="primary" icon="plus">{{ __('Add spreadsheet') }}</flux:button>
            </flux:modal.trigger>
        </x-slot:actions>
    </x-page-heading>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Tabs') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column>{{ __('Last sync') }}</flux:table.column>
            <flux:table.column align="end"></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->spreadsheets as $spreadsheet)
                <flux:table.row :key="$spreadsheet->id">
                    <flux:table.cell variant="strong">
                        <flux:link :href="route('spreadsheets.show', $spreadsheet)" wire:navigate>{{ $spreadsheet->name }}</flux:link>
                    </flux:table.cell>

                    <flux:table.cell>{{ $spreadsheet->tabs_count }}</flux:table.cell>

                    <flux:table.cell>
                        <flux:badge size="sm" :color="$spreadsheet->is_active ? 'green' : 'zinc'">
                            {{ $spreadsheet->is_active ? __('Active') : __('Paused') }}
                        </flux:badge>
                    </flux:table.cell>

                    <flux:table.cell>
                        @if ($run = $spreadsheet->latestSyncRun)
                            <div class="flex items-center gap-2">
                                <x-sync-status :status="$run->status" :warnings="count($run->warnings ?? [])" />
                                <span>{{ $run->started_at->diffForHumans() }}</span>
                            </div>
                        @else
                            {{ __('Never') }}
                        @endif
                    </flux:table.cell>

                    <flux:table.cell align="end">
                        <div class="flex justify-end gap-2">
                            @if ($spreadsheet->latestSyncRun?->isPending())
                                <flux:button size="sm" icon="arrow-path" disabled>{{ __('Syncing...') }}</flux:button>
                            @else
                                <flux:button size="sm" icon="arrow-path" wire:click="sync({{ $spreadsheet->id }})">{{ __('Sync now') }}</flux:button>
                            @endif
                            <flux:button size="sm" variant="ghost" wire:click="toggle({{ $spreadsheet->id }})">
                                {{ $spreadsheet->is_active ? __('Pause') : __('Activate') }}
                            </flux:button>
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="delete({{ $spreadsheet->id }})"
                                wire:confirm="{{ __('Delete this spreadsheet with its tabs, mappings and sync history? Imported data is kept.') }}"
                            />
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">{{ __('No spreadsheets yet.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="add-spreadsheet" focusable class="max-w-lg">
        <form wire:submit="create" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add spreadsheet') }}</flux:heading>

                <flux:subheading>
                    {{ __('Share the sheet with this account (Viewer) first:') }}
                    <span class="font-medium text-zinc-800 dark:text-white">{{ $this->serviceAccountEmail }}</span>
                </flux:subheading>
            </div>

            <flux:input wire:model="name" :label="__('Name')" :placeholder="__('Sales – Store D')" required />

            <flux:input wire:model="url" :label="__('Spreadsheet URL or ID')" placeholder="https://docs.google.com/spreadsheets/d/..." required />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Add') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
