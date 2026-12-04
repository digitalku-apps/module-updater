<?php

use Digitalku\Modules\Updater\Http\Controllers\UpdateController;
use Illuminate\Support\Facades\Route;

Route::get('/', [UpdateController::class, 'index'])->middleware('can:updater.update.view')->name('index');
Route::post('check', [UpdateController::class, 'check'])->middleware(['can:updater.update.view', 'throttle:10,1'])->name('check');
Route::middleware('can:updater.update.run')->group(function () {
    Route::post('run', [UpdateController::class, 'run'])->name('run');
    Route::get('finish', [UpdateController::class, 'finishing'])->name('finishing');
    Route::post('finish', [UpdateController::class, 'finish'])->name('finish');
});
