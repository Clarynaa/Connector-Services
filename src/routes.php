<?php

use Illuminate\Support\Facades\Route;
use SeatPlugins\ConnectorServices\Http\{PlayerController, SettingsController};

Route::prefix('communications')->name('connectors.')->middleware(['web', 'auth', 'locale'])->group(function () {
    Route::get('/', [PlayerController::class, 'index'])->name('index');
    Route::middleware('can:communications.manage')->prefix('settings')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('settings');
        Route::get('new/{driver}', [SettingsController::class, 'create'])->name('create');
        Route::post('new/{driver}', [SettingsController::class, 'store'])->name('store');
        Route::get('{server}', [SettingsController::class, 'edit'])->name('edit');
        Route::put('{server}', [SettingsController::class, 'update'])->name('update');
        Route::delete('{server}', [SettingsController::class, 'destroy'])->name('delete');
    });

    Route::get('{server}/info', [PlayerController::class, 'info'])->name('info');
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('{server}/join', [PlayerController::class, 'join'])->name('join');
        Route::get('{server}/callback', [PlayerController::class, 'callback'])->name('callback');
        Route::post('{server}/verify', [PlayerController::class, 'verify'])->name('verify');
        Route::post('{server}/reset', [PlayerController::class, 'reset'])->name('reset');
        Route::post('{server}/sync', [PlayerController::class, 'sync'])->name('sync');
    });
});
