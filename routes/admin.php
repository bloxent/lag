<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lag\AdminController;

// /api/admin/extensions/lag, administrators only.
Route::get('/', [AdminController::class, 'index']);
