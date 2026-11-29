<?php

use App\Enums\DataType;
use App\Enums\SyncMode;
use App\Models\TableMapping;
use App\Services\Google\GoogleSheetsClient;
use App\Services\Sync\SchemaSynchronizer;
use Flux\Flux;
use Google\Service\Exception as GoogleException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Table mapping')] class extends Component {
    public TableMapping $mapping;

    public string $targetTable = '';
    public string $syncMode = 'upsert';
    public array $uniqueKeys = [];
    public bool $isActive = false;

    /** @var list<string> column names in the sheet's header row */
    public array $sheetHeaders = [];

    public string $sourceColumn = '';
    public string $targetColumn = '';
    public string $dataType = 'string';
    public bool $isNullable = true;

    /**
     * Fill the form and read the header row from Google (empty if the sheet can't be opened).
     */
    public function mount(TableMapping $mapping, GoogleSheetsClient $sheets): void
    {
        $this->mapping = $mapping->load('sheetTab.spreadsheet');
        $this->targetTable = $mapping->target_table;
        $this->syncMode = $mapping->sync_mode->value;
        $this->uniqueKeys = $mapping->unique_keys ?? [];
        $this->isActive = $mapping->is_active;

        $tab = $mapping->sheetTab;
        $range = "'" . str_replace("'", "''", $tab->tab_name) . "'!{$tab->header_row}:{$tab->header_row}";

        try {
            $this->sheetHeaders = array_values(array_filter(array_map('trim', $sheets->values($tab->spreadsheet->google_spreadsheet_id, $range)[0] ?? [])));
        } catch (GoogleException) {
            $this->sheetHeaders = [];
        }
    }

    /**
     * Column mappings in the order they were added.
     */
    #[Computed]
    public function columns(): Collection
    {
        return $this->mapping->columnMappings()->orderBy('id')->get();
    }

    /**
     * Columns that can be part of the unique key (text columns can't be indexed).
     *
     * @return list<string>
     */
    #[Computed]
    public function keyCandidates(): array
    {
        return $this->columns->reject(fn($column) => $column->data_type === DataType::TEXT)->pluck('target_column')->all();
    }

    /**
     * Sheet headers that are not mapped yet.
     *
     * @return list<string>
     */
    #[Computed]
    public function unmappedHeaders(): array
    {
        return array_values(array_diff($this->sheetHeaders, $this->columns->pluck('source_column')->all()));
    }

    /**
     * Suggest a DB column name when a sheet column is picked ("Product Name" -> "product_name").
     */
    public function updatedSourceColumn(string $value): void
    {
        $this->targetColumn = Str::slug($value, '_');
    }

    /**
     * Save the mapping settings; a mapping can only be activated once it is complete.
     */
    public function save(): void
    {
        $this->uniqueKeys = array_values(array_intersect($this->keyCandidates, $this->uniqueKeys));
        sort($this->uniqueKeys);

        if ($this->isActive && $this->columns->isEmpty()) {
            $this->addError('isActive', __('Add at least one column before activating.'));

            return;
        }

        $this->validate([
            'targetTable' => ['required', 'string', 'regex:' . SchemaSynchronizer::IDENTIFIER, Rule::unique('table_mappings', 'target_table')->where('sheet_tab_id', $this->mapping->sheet_tab_id)->ignore($this->mapping->id)],
            'syncMode' => ['required', Rule::enum(SyncMode::class)],
            'uniqueKeys' => ['array', Rule::requiredIf($this->isActive && $this->syncMode === SyncMode::UPSERT->value)],
            'isActive' => ['boolean'],
        ], [
            'targetTable.regex' => __('Use lowercase letters, numbers and underscores, starting with a letter (max 50).'),
            'uniqueKeys.required' => __('Upsert needs at least one unique key to recognise existing rows.'),
        ]);

        if ($this->syncMode === SyncMode::UPSERT->value && ($conflict = $this->conflictingKeys()) !== null) {
            $this->addError('uniqueKeys', __('Other mappings into this table use the keys [:keys]. All mappings into one table must use the same keys.', ['keys' => implode(', ', $conflict)]));

            return;
        }

        $this->mapping->update([
            'target_table' => $this->targetTable,
            'sync_mode' => $this->syncMode,
            'unique_keys' => $this->uniqueKeys ?: null,
            'is_active' => $this->isActive,
        ]);

        Flux::toast(variant: 'success', text: __('Mapping saved.'));
    }

    /**
     * Add a column mapping; the DB column is created on the next sync.
     */
    public function addColumn(): void
    {
        $this->validate([
            'sourceColumn' => ['required', 'string', 'max:255'],
            'targetColumn' => [
                'required',
                'string',
                'regex:' . SchemaSynchronizer::IDENTIFIER,
                Rule::notIn(SchemaSynchronizer::BASE_COLUMNS),
                Rule::unique('column_mappings', 'target_column')->where('table_mapping_id', $this->mapping->id),
            ],
            'dataType' => ['required', Rule::enum(DataType::class)],
            'isNullable' => ['boolean'],
        ], [
            'targetColumn.regex' => __('Use lowercase letters, numbers and underscores, starting with a letter (max 50).'),
            'targetColumn.not_in' => __('This name is reserved.'),
        ]);

        $this->mapping->columnMappings()->create([
            'source_column' => $this->sourceColumn,
            'target_column' => $this->targetColumn,
            'data_type' => $this->dataType,
            'is_nullable' => $this->isNullable,
        ]);

        $this->reset('sourceColumn', 'targetColumn', 'dataType', 'isNullable');
        unset($this->columns, $this->keyCandidates, $this->unmappedHeaders);

        Flux::toast(variant: 'success', text: __('Column added. It is created in the table on the next sync.'));
    }

    /**
     * Remove a column mapping (the DB column and its data stay). Key columns can't be removed.
     */
    public function deleteColumn(int $id): void
    {
        $column = $this->mapping->columnMappings()->findOrFail($id);

        if (in_array($column->target_column, $this->mapping->unique_keys ?? [], true)) {
            Flux::toast(variant: 'danger', text: __('Remove it from the unique keys and save first.'));

            return;
        }

        $column->delete();

        unset($this->columns, $this->keyCandidates, $this->unmappedHeaders);
    }

    /**
     * Keys used by other upsert mappings into the same table, if they differ from ours.
     *
     * @return list<string>|null
     */
    private function conflictingKeys(): ?array
    {
        $others = TableMapping::where('target_table', $this->targetTable)
            ->where('id', '!=', $this->mapping->id)
            ->where('sync_mode', SyncMode::UPSERT)
            ->whereNotNull('unique_keys')
            ->get();

        foreach ($others as $other) {
            $keys = $other->unique_keys;
            sort($keys);

            if ($keys !== $this->uniqueKeys) {
                return $keys;
            }
        }

        return null;
    }
}; ?>

<section class="w-full">
    <x-page-heading
        :heading="$mapping->tableName()"
        :subheading="__(':spreadsheet → tab \':tab\'', ['spreadsheet' => $mapping->sheetTab->spreadsheet->name, 'tab' => $mapping->sheetTab->tab_name])"
    >
        <x-slot:actions>
            <flux:button :href="route('spreadsheets.show', $mapping->sheetTab->spreadsheet_id)" variant="ghost" icon="arrow-left" wire:navigate>{{ __('Back') }}</flux:button>
        </x-slot:actions>
    </x-page-heading>

    <div class="grid gap-10 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <div>
                <flux:heading size="lg">{{ __('Columns') }}</flux:heading>
                <flux:subheading>{{ __('Sheet columns are matched by name, so their position in the sheet doesn\'t matter. New columns are added to the table on the next sync; removed ones stay in the table.') }}</flux:subheading>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Sheet column') }}</flux:table.column>
                    <flux:table.column>{{ __('DB column') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column>{{ __('Empty allowed') }}</flux:table.column>
                    <flux:table.column align="end"></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->columns as $column)
                        <flux:table.row :key="$column->id">
                            <flux:table.cell>{{ $column->source_column }}</flux:table.cell>
                            <flux:table.cell variant="strong">
                                {{ $column->target_column }}

                                @if (in_array($column->target_column, $mapping->unique_keys ?? [], true))
                                    <flux:badge size="sm" color="blue" class="ms-1">{{ __('key') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $column->data_type->value }}</flux:table.cell>
                            <flux:table.cell>{{ $column->is_nullable ? __('Yes') : __('No') }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    wire:click="deleteColumn({{ $column->id }})"
                                    wire:confirm="{{ __('Remove this column from the mapping? The DB column and its data are kept.') }}"
                                />
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No columns yet.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>

            <form wire:submit="addColumn" class="rounded-xl border border-neutral-200 p-4 dark:border-neutral-700">
                <flux:heading class="mb-4">{{ __('Add column') }}</flux:heading>

                <div class="grid gap-4 md:grid-cols-2">
                    @if ($sheetHeaders !== [])
                        <flux:select wire:model.live="sourceColumn" :label="__('Sheet column')" :placeholder="__('Choose a column...')">
                            @foreach ($sheetHeaders as $header)
                                <flux:select.option :value="$header">{{ $header }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @else
                        <flux:input wire:model.live.blur="sourceColumn" :label="__('Sheet column')" required />
                    @endif

                    <flux:input wire:model="targetColumn" :label="__('DB column')" required />

                    <flux:select wire:model="dataType" :label="__('Type')">
                        @foreach (\App\Enums\DataType::cases() as $type)
                            <flux:select.option :value="$type->value">{{ $type->value }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <div class="flex items-end pb-2">
                        <flux:checkbox wire:model="isNullable" :label="__('Empty values allowed')" />
                    </div>
                </div>

                <flux:button type="submit" icon="plus" class="mt-4">{{ __('Add column') }}</flux:button>
            </form>

            @if ($this->unmappedHeaders !== [])
                <div class="flex flex-wrap items-center gap-2">
                    <flux:text size="sm">{{ __('Not imported from the sheet:') }}</flux:text>

                    @foreach ($this->unmappedHeaders as $header)
                        <flux:badge size="sm">{{ $header }}</flux:badge>
                    @endforeach
                </div>
            @elseif ($sheetHeaders === [])
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Could not read the header row from Google, type the sheet column names by hand.')" />
            @endif
        </div>

        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ __('Settings') }}</flux:heading>

            <flux:input
                wire:model="targetTable"
                :label="__('Target table')"
                :description="__('Saved as \':prefix\' + this name. Renaming creates a new table on the next sync.', ['prefix' => \App\Models\TableMapping::TABLE_PREFIX])"
                required
            />

            <flux:select wire:model.live="syncMode" :label="__('Sync mode')">
                <flux:select.option value="upsert">{{ __('Upsert') }}</flux:select.option>
                <flux:select.option value="replace">{{ __('Replace') }}</flux:select.option>
                <flux:select.option value="append">{{ __('Append') }}</flux:select.option>
            </flux:select>

            @if ($syncMode === 'upsert')
                <flux:checkbox.group wire:model="uniqueKeys" :label="__('Unique keys')" :description="__('Columns that identify a row, e.g. date + product. Existing rows with the same keys are updated.')">
                    @forelse ($this->keyCandidates as $candidate)
                        <flux:checkbox :value="$candidate" :label="$candidate" />
                    @empty
                        <flux:text size="sm">{{ __('Add columns first.') }}</flux:text>
                    @endforelse
                </flux:checkbox.group>
            @else
                <flux:text size="sm">
                    {{ $syncMode === 'replace' ? __('Every sync deletes this sheet\'s rows from the table and inserts them again.') : __('Every sync inserts all rows again, duplicates included.') }}
                </flux:text>
            @endif

            <flux:switch wire:model="isActive" :label="__('Active')" align="left" />
            <flux:error name="isActive" />

            <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
        </form>
    </div>
</section>
