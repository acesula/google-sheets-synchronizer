@props([
    'status',
    'warnings' => 0,
])

@php
    $color = match ($status) {
        \App\Enums\SyncStatus::SUCCESS => 'green',
        \App\Enums\SyncStatus::FAILED => 'red',
        \App\Enums\SyncStatus::QUEUED => 'zinc',
        default => 'yellow',
    };
@endphp

<span class="inline-flex items-center gap-1">
    <flux:badge size="sm" :color="$color">{{ __(ucfirst($status->value)) }}</flux:badge>

    @if ($warnings > 0)
        <flux:badge size="sm" color="amber" icon="exclamation-triangle">{{ trans_choice(':count warning|:count warnings', $warnings) }}</flux:badge>
    @endif
</span>
