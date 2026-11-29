<?php

use App\Enums\SyncMode;
use App\Jobs\SyncSpreadsheet;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\TableMapping;
use App\Services\Google\GoogleSheetsClient;
use App\Services\Sync\SchemaSynchronizer;
use Flux\Flux;
use Google\Service\Exception as GoogleException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Spreadsheet')] class extends Component {
    public Spreadsheet $spreadsheet;

    public string $name = '';
    public bool $isActive = true;

    /** @var list<string> */
    public array $googleTabs = [];

    public string $tabName = '';
    public int $headerRow = 1;

    public ?int $mappingTabId = null;
    public string $targetTable = '';
    public string $syncMode = SyncMode::UPSERT->value;

    /**
     * Fill the form and load the tab names from Google.
     */
    public function mount(Spreadsheet $spreadsheet, GoogleSheetsClient $sheets): void
    {
        $this->spreadsheet = $spreadsheet;
        $this->name = $this->spreadsheet->name;
        $this->isActive = $this->spreadsheet->is_active;

        try {
            $this->googleTabs = $sheets->sheetTitles($this->spreadsheet->google_spreadsheet_id);
        } catch (GoogleException) {
            $this->googleTabs = [];
        }
    }

    /**
     * Tabs with their table mappings.
     */
    #[Computed]
    public function tabs(): Collection
    {
        return $this->spreadsheet->tabs()->with(['tableMappings' => fn($query) => $query->withCount('columnMappings')])->orderBy('tab_name')->get();
    }

    /**
     * Google tabs that haven't been added yet.
     *
     * @return list<string>
     */
    #[Computed]
    public function newGoogleTabs(): array
    {
        return array_values(array_diff($this->googleTabs, $this->tabs->pluck('tab_name')->all()));
    }

    /**
     * Last 5 sync runs of this spreadsheet.
     */
    #[Computed]
    public function runs(): Collection
    {
        return $this->spreadsheet->syncRuns()->latest('started_at')->latest('id')->limit(5)->get();
    }

    /**
     * Check if a sync of this spreadsheet is queued or running.
     */
    #[Computed]
    public function syncing(): bool
    {
        return (bool) $this->runs->first()?->isPending();
    }

    /**
     * Save name and active flag.
     */
    public function save(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'isActive' => ['boolean'],
        ]);

        $this->spreadsheet->update(['name' => $validated['name'], 'is_active' => $validated['isActive']]);

        Flux::toast(variant: 'success', text: __('Spreadsheet saved.'));
    }

    /**
     * Queue a sync of this spreadsheet in the background.
     */
    public function sync(): void
    {
        SyncSpreadsheet::start($this->spreadsheet)
            ? Flux::toast(text: __('Sync started. Recent syncs update when it is done.'))
            : Flux::toast(variant: 'warning', text: __('A sync of this spreadsheet is already queued or running.'));

        unset($this->runs, $this->syncing);
    }

    /**
     * Add a tab to import.
     */
    public function addTab(): void
    {
        $this->validate([
            'tabName' => ['required', 'string', 'max:255', Rule::unique('sheet_tabs', 'tab_name')->where('spreadsheet_id', $this->spreadsheet->id)],
            'headerRow' => ['required', 'integer', 'min:1'],
        ]);

        $this->spreadsheet->tabs()->create(['tab_name' => $this->tabName, 'header_row' => $this->headerRow]);

        $this->reset('tabName', 'headerRow');
        unset($this->tabs, $this->newGoogleTabs);

        Flux::modal('add-tab')->close();
        Flux::toast(variant: 'success', text: __('Tab added.'));
    }

    /**
     * Pause or resume importing a tab.
     */
    public function toggleTab(int $id): void
    {
        $tab = $this->spreadsheet->tabs()->findOrFail($id);
        $tab->update(['is_active' => !$tab->is_active]);

        unset($this->tabs);
    }

    /**
     * Delete a tab with its mappings (imported data stays).
     */
    public function deleteTab(int $id): void
    {
        $this->spreadsheet->tabs()->findOrFail($id)->delete();

        unset($this->tabs, $this->newGoogleTabs);

        Flux::toast(text: __('Tab deleted.'));
    }

    /**
     * Open the "add mapping" modal for a tab.
     */
    public function newMapping(int $tabId): void
    {
        $this->resetValidation();
        $this->reset('targetTable', 'syncMode');
        $this->mappingTabId = $tabId;

        Flux::modal('add-mapping')->show();
    }

    /**
     * Create a table mapping and open its editor.
     */
    public function addMapping(): void
    {
        $tab = SheetTab::where('spreadsheet_id', $this->spreadsheet->id)->findOrFail($this->mappingTabId);

        $this->validate([
            'targetTable' => ['required', 'string', 'regex:' . SchemaSynchronizer::IDENTIFIER, Rule::unique('table_mappings', 'target_table')->where('sheet_tab_id', $tab->id)],
            'syncMode' => ['required', Rule::enum(SyncMode::class)],
        ], [
            'targetTable.regex' => __('Use lowercase letters, numbers and underscores, starting with a letter (max 50).'),
        ]);

        $mapping = $tab->tableMappings()->create([
            'target_table' => $this->targetTable,
            'sync_mode' => $this->syncMode,
            'is_active' => false,
        ]);

        $this->redirectRoute('mappings.edit', $mapping, navigate: true);
    }

    /**
     * Delete a table mapping.
     */
    public function deleteMapping(int $id): void
    {
        TableMapping::whereIn('sheet_tab_id', $this->tabs->pluck('id'))->findOrFail($id)->delete();

        unset($this->tabs);

        Flux::toast(text: __('Mapping deleted.'));
    }
}; ?>

<section class="w-full" @if ($this->syncing) wire:poll.3s @endif>
    <x-page-heading :heading="$spreadsheet->name" :subheading="__('Tabs and the tables they are imported into')">
        <x-slot:actions>
            <flux:button :href="route('spreadsheets.index')" variant="ghost" icon="arrow-left" wire:navigate>{{ __('Back') }}</flux:button>
            <flux:button
                :href="'https://docs.google.com/spreadsheets/d/' . $spreadsheet->google_spreadsheet_id"
                target="_blank"
                variant="ghost"
                icon="arrow-top-right-on-square"
            >{{ __('Open sheet') }}</flux:button>
            @if ($this->syncing)
                <flux:button variant="primary" icon="arrow-path" disabled>{{ __('Syncing...') }}</flux:button>
            @else
                <flux:button variant="primary" icon="arrow-path" wire:click="sync">{{ __('Sync now') }}</flux:button>
            @endif
        </x-slot:actions>
    </x-page-heading>

    <div class="grid gap-10 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <div class="flex items-center justify-between">
                <flux:heading size="lg">{{ __('Tabs') }}</flux:heading>

                <flux:modal.trigger name="add-tab">
                    <flux:button size="sm" icon="plus">{{ __('Add tab') }}</flux:button>
                </flux:modal.trigger>
            </div>

            @if ($googleTabs === [])
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Could not read this spreadsheet from Google. Check that it is shared with the service account.')" />
            @endif

            @forelse ($this->tabs as $tab)
                <div wire:key="tab-{{ $tab->id }}" class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <flux:heading>{{ $tab->tab_name }}</flux:heading>
                            <flux:badge size="sm" :color="$tab->is_active ? 'green' : 'zinc'">{{ $tab->is_active ? __('Active') : __('Paused') }}</flux:badge>
                            <flux:text size="sm">{{ __('Header row :row', ['row' => $tab->header_row]) }}</flux:text>
                        </div>

                        <div class="flex gap-2">
                            <flux:button size="sm" icon="plus" wire:click="newMapping({{ $tab->id }})">{{ __('Add mapping') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="toggleTab({{ $tab->id }})">{{ $tab->is_active ? __('Pause') : __('Activate') }}</flux:button>
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="deleteTab({{ $tab->id }})"
                                wire:confirm="{{ __('Delete this tab and its mappings? Imported data is kept.') }}"
                            />
                        </div>
                    </div>

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Target table') }}</flux:table.column>
                            <flux:table.column>{{ __('Mode') }}</flux:table.column>
                            <flux:table.column>{{ __('Unique keys') }}</flux:table.column>
                            <flux:table.column>{{ __('Columns') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column align="end"></flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($tab->tableMappings as $mapping)
                                <flux:table.row :key="$mapping->id">
                                    <flux:table.cell variant="strong">
                                        <flux:link :href="route('mappings.edit', $mapping)" wire:navigate>{{ $mapping->tableName() }}</flux:link>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $mapping->sync_mode->value }}</flux:table.cell>
                                    <flux:table.cell>{{ implode(', ', $mapping->unique_keys ?? []) ?: '-' }}</flux:table.cell>
                                    <flux:table.cell>{{ $mapping->column_mappings_count }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$mapping->is_active ? 'green' : 'zinc'">{{ $mapping->is_active ? __('Active') : __('Inactive') }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <div class="flex justify-end gap-2">
                                            <flux:button size="sm" variant="ghost" icon="pencil-square" :href="route('mappings.edit', $mapping)" wire:navigate />
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                icon="trash"
                                                wire:click="deleteMapping({{ $mapping->id }})"
                                                wire:confirm="{{ __('Delete this mapping? The table and its data are kept.') }}"
                                            />
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="6">{{ __('Not imported anywhere yet. Add a mapping to choose a target table.') }}</flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </div>
            @empty
                <flux:text>{{ __('No tabs yet. Add the tab you want to import.') }}</flux:text>
            @endforelse
        </div>

        <div class="space-y-10">
            <form wire:submit="save" class="space-y-6">
                <flux:heading size="lg">{{ __('Settings') }}</flux:heading>

                <flux:input wire:model="name" :label="__('Name')" required />

                <flux:input :value="$spreadsheet->google_spreadsheet_id" :label="__('Google spreadsheet ID')" readonly copyable />

                <flux:switch wire:model="isActive" :label="__('Include in the daily sync')" align="left" />

                <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
            </form>

            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <flux:heading size="lg">{{ __('Recent syncs') }}</flux:heading>
                    <flux:link :href="route('sync-runs.index')" wire:navigate class="text-sm">{{ __('All runs') }}</flux:link>
                </div>

                @forelse ($this->runs as $run)
                    <div wire:key="run-{{ $run->id }}" class="space-y-1">
                        <div class="flex items-center gap-2">
                            <x-sync-status :status="$run->status" :warnings="count($run->warnings ?? [])" />
                            <flux:text size="sm">{{ $run->started_at->diffForHumans() }} · {{ __(':rows rows', ['rows' => $run->rows_written]) }}</flux:text>
                        </div>

                        @if ($run->error)
                            <flux:text size="sm" class="text-red-600 dark:text-red-400">{{ $run->error }}</flux:text>
                        @endif

                        @foreach ($run->warnings ?? [] as $warning)
                            <flux:text size="sm" class="text-amber-600 dark:text-amber-400">{{ $warning }}</flux:text>
                        @endforeach
                    </div>
                @empty
                    <flux:text>{{ __('Not synced yet.') }}</flux:text>
                @endforelse
            </div>
        </div>
    </div>

    <flux:modal name="add-tab" focusable class="max-w-lg">
        <form wire:submit="addTab" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add tab') }}</flux:heading>
                <flux:subheading>{{ __('Which tab of the spreadsheet to import, and the row its column names are in.') }}</flux:subheading>
            </div>

            @if ($this->newGoogleTabs !== [])
                <flux:select wire:model="tabName" :label="__('Tab')" :placeholder="__('Choose a tab...')">
                    @foreach ($this->newGoogleTabs as $googleTab)
                        <flux:select.option :value="$googleTab">{{ $googleTab }}</flux:select.option>
                    @endforeach
                </flux:select>
            @else
                <flux:input wire:model="tabName" :label="__('Tab name')" required />
            @endif

            <flux:input wire:model="headerRow" :label="__('Header row')" type="number" min="1" required />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Add') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="add-mapping" focusable class="max-w-lg">
        <form wire:submit="addMapping" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add mapping') }}</flux:heading>
                <flux:subheading>{{ __('The table is created on the next sync, prefixed with ":prefix".', ['prefix' => \App\Models\TableMapping::TABLE_PREFIX]) }}</flux:subheading>
            </div>

            <flux:input wire:model="targetTable" :label="__('Target table')" placeholder="sales" required />

            <flux:select wire:model="syncMode" :label="__('Sync mode')">
                @foreach (\App\Enums\SyncMode::cases() as $mode)
                    <flux:select.option :value="$mode->value">{{ $mode->label() }}: {{ $mode->description() }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Continue') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
