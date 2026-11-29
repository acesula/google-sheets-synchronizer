<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

    Route::livewire('spreadsheets', 'pages::spreadsheets.index')->name('spreadsheets.index');
    Route::livewire('spreadsheets/{spreadsheet}', 'pages::spreadsheets.show')->name('spreadsheets.show');
    Route::livewire('mappings/{mapping}', 'pages::mappings.edit')->name('mappings.edit');
    Route::livewire('sync-runs', 'pages::sync-runs.index')->name('sync-runs.index');
});

require __DIR__.'/settings.php';
