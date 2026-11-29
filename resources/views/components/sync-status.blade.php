@props([
    'status',
])

@php
    $color = match ($status) {
        \App\Enums\SyncStatus::SUCCESS => 'green',
        \App\Enums\SyncStatus::FAILED => 'red',
        default => 'yellow',
    };
@endphp

<flux:badge size="sm" :color="$color">{{ __(ucfirst($status->value)) }}</flux:badge>
