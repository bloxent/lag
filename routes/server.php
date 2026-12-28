<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lag\CompareController;
use Lag\NowController;
use Lag\SettingsController;
use Lag\WatchController;

// /api/client/servers/{server}/extensions/lag. The panel lets every person of a server through: each action checks its own rights.
Route::get('/here', [NowController::class, 'here']);
Route::get('/now', [NowController::class, 'now'])->middleware('throttle:60,1,lag-now');
Route::get('/closer', [NowController::class, 'closing']);
Route::get('/settings', [SettingsController::class, 'index'])->middleware('throttle:60,1,lag-settings');
Route::get('/compare', [CompareController::class, 'index']);
Route::get('/watch', [WatchController::class, 'index']);
Route::get('/watch/{moment}', [WatchController::class, 'moment'])->whereNumber('moment');

// The panel counts a limit without a name of its own for all extensions together: used up here, it would shut the pages of others.
Route::middleware('throttle:30,1,lag-do')->group(function (): void {
    Route::post('/closer', [NowController::class, 'closer']);
    Route::post('/settings', [SettingsController::class, 'save']);
    Route::post('/start', [SettingsController::class, 'start']);
    Route::post('/changes/{change}/back', [SettingsController::class, 'back'])->whereNumber('change');
    Route::post('/compare', [CompareController::class, 'begin']);
    Route::delete('/compare/{measure}', [CompareController::class, 'drop'])->whereNumber('measure');
    Route::put('/watch', [WatchController::class, 'switch']);
    Route::delete('/watch', [WatchController::class, 'forget']);
});
